// The step that joins the Wi-Fi network a scanned key carried, run as root and never as the reader's
// user, since the reader has no power over the computer's network. The path unit makerhome-wifi.path
// starts it whenever the reader leaves a network in its own folder.
//
//	makerhome-wifi    read the network the reader left, check it again, save it as the reader's
//	                  NetworkManager profile, bring it up, and remove the file
//
// It joins by nmcli, the command line of NetworkManager, which Raspberry Pi OS uses for its network
// from Bookworm on. The profile is one of NetworkManager's own, which NetworkManager keeps where it
// keeps every network and joins again after a restart whenever it is in range. A new network replaces
// the reader's profile, and leaves any network the Pi was given by hand. The file is removed whatever
// happens, so a network that cannot be joined is not tried again and again. The password is never
// logged. What a network is, and how it is checked, is in internal/wifi.
package main

import (
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"

	"makerhome/referenceReader/internal/wifi"
)

// largest is the most a network's file may hold; a real one is far smaller.
const largest = 4096

func main() {
	state := flag.String("state", "/var/lib/makerhome-reader", "the reader's own folder")
	iface := flag.String("interface", "", "the Wi-Fi interface to join on, and empty for any")
	nmcli := flag.String("nmcli", "nmcli", "NetworkManager's command line")
	flag.Parse()
	log := slog.New(slog.NewTextHandler(os.Stdout, nil))
	path := filepath.Join(*state, wifi.Pending)
	network, err := take(path)
	if errors.Is(err, os.ErrNotExist) {
		return
	}
	if err != nil {
		log.Error("the Wi-Fi network the reader left cannot be used, and was removed", "error", err)
		os.Exit(1)
	}
	run := func(arguments ...string) (string, error) {
		out, err := exec.Command(*nmcli, arguments...).CombinedOutput()
		return hide(string(out), network.Password), err
	}
	if err := join(network, *iface, run, log); err != nil {
		log.Error("the Wi-Fi network could not be saved", "ssid", network.SSID, "error", err)
		os.Exit(1)
	}
}

// take reads the network the reader left and removes the file, whatever it holds. The file must be a
// plain file, never a link, since its folder is the reader's and root must not be led to read
// another file through it.
func take(path string) (wifi.Network, error) {
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		if !errors.Is(err, os.ErrNotExist) {
			os.Remove(path)
		}
		return wifi.Network{}, err
	}
	defer os.Remove(path)
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return wifi.Network{}, fmt.Errorf("reading the network's file: %w", err)
	}
	if !info.Mode().IsRegular() || info.Size() > largest {
		return wifi.Network{}, errors.New("the network's file is not a plain file of a few lines")
	}
	text, err := io.ReadAll(io.LimitReader(file, largest+1))
	if err != nil {
		return wifi.Network{}, fmt.Errorf("reading the network's file: %w", err)
	}
	return wifi.Decode(text)
}

// join replaces the reader's profile with the network and brings it up. A network out of range is
// still saved, and joined when it comes in range, so a failure to bring it up is logged and is not an
// error.
func join(network wifi.Network, iface string, run func(arguments ...string) (string, error), log *slog.Logger) error {
	if _, err := run("connection", "delete", "id", wifi.Profile); err == nil {
		log.Info("removed the reader's earlier Wi-Fi network")
	}
	if out, err := run(network.AddArguments(iface)...); err != nil {
		return fmt.Errorf("saving the profile: %w: %s", err, strings.TrimSpace(out))
	}
	log.Info("saved the Wi-Fi network as the reader's profile", "ssid", network.SSID, "profile", wifi.Profile)
	if out, err := run("connection", "up", "id", wifi.Profile); err != nil {
		log.Info("the Wi-Fi network is saved and not joined yet: it is joined when it is in range", "ssid", network.SSID, "error", err, "said", strings.TrimSpace(out))
		return nil
	}
	log.Info("joined the Wi-Fi network", "ssid", network.SSID)
	return nil
}

// hide takes a password out of what nmcli said, so it is never logged.
func hide(said, password string) string {
	if password == "" {
		return said
	}
	return strings.ReplaceAll(said, password, "(password)")
}
