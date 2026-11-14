// The stand-in server: a program of its own that answers the reader's calls as the member system will,
// for a bench with no member system. What it answers is internal/standin's. This program reads its
// flags, makes its certificate and listens. It is never part of the reader and never guards anything.
//
// Sent the signal USR1, it marks what it plays out of service, and sent it again, back in service.
package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"flag"
	"fmt"
	"log/slog"
	"math/big"
	"net"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"makerhome/referenceReader/internal/standin"
)

// values gathers each -value flag, name=text, where a | splits the text into the lines of a list.
type values []standin.Value

func (v *values) String() string { return fmt.Sprint(len(*v), " values") }

func (v *values) Set(text string) error {
	name, value, ok := strings.Cut(text, "=")
	if !ok || name == "" {
		return fmt.Errorf("%q is not name=text", text)
	}
	if strings.Contains(value, "|") {
		*v = append(*v, standin.Value{Name: name, Text: strings.Split(value, "|")})
		return nil
	}
	*v = append(*v, standin.Value{Name: name, Text: value})
	return nil
}

func main() {
	listen := flag.String("listen", "127.0.0.1:8443", "the address to answer on")
	folder := flag.String("folder", "standInServer", "where the stand-in's certificate is kept")
	names := flag.String("names", "localhost,127.0.0.1", "the names and addresses the reader calls it by")
	plays := flag.String("plays", "door", "what the stand-in plays: door, or device, which opens sessions")
	ending := flag.String("ending", "onAndOff", "how a device's session ends: onAndOff, by scanning off or Done, or onOnly, where a scan extends it")
	seconds := flag.Int("seconds", 0, "how long an allowed answer leaves the latch on: 5 for a door and 300 for a device when left out")
	class := flag.Bool("class", false, "send the classInSession waiting screen")
	layout := flag.String("layout", "", "send this layout as the waiting screen, with the -value flags as its values")
	noScreen := flag.Bool("noScreen", false, "send no waiting screen, so the reader shows the words in its own settings")
	outOfService := flag.String("outOfService", "", "start out of service, with this reason")
	var sent values
	flag.Var(&sent, "value", "a value of the waiting screen, as name=text, where a | splits a list; give it more than once")
	flag.Parse()
	log := slog.New(slog.NewTextHandler(os.Stdout, nil))

	if *plays != "door" && *plays != "device" {
		log.Error("the stand-in server could not start", "error", fmt.Sprintf("%q is not door or device", *plays))
		os.Exit(2)
	}
	if *ending != "onAndOff" && *ending != "onOnly" {
		log.Error("the stand-in server could not start", "error", fmt.Sprintf("%q is not onAndOff or onOnly", *ending))
		os.Exit(2)
	}
	screen := standin.Welcome()
	switch {
	case *noScreen:
		screen = nil
	case *layout != "":
		screen = &standin.Screen{Layout: *layout, Values: sent}
	case *class:
		screen = standin.ClassInSession()
	case *plays == "device":
		screen = standin.DeviceScreen()
	}
	stand := standin.New(standin.Options{
		Device: *plays == "device", OnAndOff: *ending == "onAndOff", Seconds: *seconds,
		Screen: screen, OutOfService: *outOfService, Log: log,
	})

	toggles := make(chan os.Signal, 1)
	signal.Notify(toggles, syscall.SIGUSR1)
	go func() {
		for range toggles {
			stand.ToggleService()
		}
	}()

	certificate, key, err := certificateIn(*folder, strings.Split(*names, ","))
	if err != nil {
		log.Error("the stand-in server could not make its certificate", "error", err)
		os.Exit(1)
	}
	server := &http.Server{Addr: *listen, Handler: stand.Handler(), ReadHeaderTimeout: 5 * time.Second}
	layoutName := "none"
	if screen != nil {
		layoutName = screen.Layout
	}
	log.Info("the stand-in server is answering", "address", *listen, "plays", *plays, "ending", *ending, "screen", layoutName, "authority", filepath.Join(*folder, "authority.pem"))
	if err := server.ListenAndServeTLS(certificate, key); err != nil {
		log.Error("the stand-in server stopped", "error", err)
		os.Exit(1)
	}
}

// certificateIn makes, once, an authority of the stand-in's own and a certificate under it for the
// given names, and returns the certificate's two files. The reader checks the certificate as it would
// the member system's, so the authority's file is added to the Pi's trust store.
func certificateIn(folder string, names []string) (string, string, error) {
	certificate, key := filepath.Join(folder, "server.pem"), filepath.Join(folder, "server-key.pem")
	if _, err := os.Stat(certificate); err == nil {
		return certificate, key, nil
	}
	if err := os.MkdirAll(folder, 0o700); err != nil {
		return "", "", fmt.Errorf("making the folder: %w", err)
	}
	authorityKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return "", "", fmt.Errorf("making the authority's key: %w", err)
	}
	starts, ends := time.Now().Add(-time.Hour), time.Now().AddDate(5, 0, 0)
	authority := &x509.Certificate{
		SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "MakerHome stand-in server authority"},
		NotBefore: starts, NotAfter: ends, IsCA: true, BasicConstraintsValid: true,
		KeyUsage: x509.KeyUsageCertSign,
	}
	authorityBytes, err := x509.CreateCertificate(rand.Reader, authority, authority, &authorityKey.PublicKey, authorityKey)
	if err != nil {
		return "", "", fmt.Errorf("making the authority: %w", err)
	}
	serverKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return "", "", fmt.Errorf("making the certificate's key: %w", err)
	}
	server := &x509.Certificate{
		SerialNumber: big.NewInt(2), Subject: pkix.Name{CommonName: "MakerHome stand-in server"},
		NotBefore: starts, NotAfter: ends,
		KeyUsage: x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	for _, name := range names {
		if ip := net.ParseIP(strings.TrimSpace(name)); ip != nil {
			server.IPAddresses = append(server.IPAddresses, ip)
		} else if strings.TrimSpace(name) != "" {
			server.DNSNames = append(server.DNSNames, strings.TrimSpace(name))
		}
	}
	serverBytes, err := x509.CreateCertificate(rand.Reader, server, authority, &serverKey.PublicKey, authorityKey)
	if err != nil {
		return "", "", fmt.Errorf("making the certificate: %w", err)
	}
	serverKeyBytes, err := x509.MarshalECPrivateKey(serverKey)
	if err != nil {
		return "", "", fmt.Errorf("writing the certificate's key: %w", err)
	}
	files := []struct {
		path  string
		kind  string
		bytes []byte
		mode  os.FileMode
	}{
		{filepath.Join(folder, "authority.pem"), "CERTIFICATE", authorityBytes, 0o644},
		{certificate, "CERTIFICATE", serverBytes, 0o644},
		{key, "EC PRIVATE KEY", serverKeyBytes, 0o600},
	}
	for _, file := range files {
		encoded := pem.EncodeToMemory(&pem.Block{Type: file.kind, Bytes: file.bytes})
		if err := os.WriteFile(file.path, encoded, file.mode); err != nil {
			return "", "", fmt.Errorf("saving %s: %w", file.path, err)
		}
	}
	return certificate, key, nil
}
