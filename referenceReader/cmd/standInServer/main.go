// The stand-in server: a program of its own that answers the reader's calls as the member system will,
// for a bench with no member system. What it answers is internal/standin's. This program reads its
// flags, makes its certificate and listens. It is never part of the reader and never guards anything.
//
// It starts playing the scene frontDoor, as a real server would for that door. With -demonstration it
// also starts by telling the reader to play that demonstration. Sent the signal USR1, it marks what it
// plays out of service, and sent it again, back in service.
//
// With -pages it also answers the bench pages on a plain port: the presenter's page of hardware,
// demonstrations, scenes and buttons, at /bench, the set-up code to hold up to a reader's scanner, at
// /bench/hardware, with the address of -address after it, the readers it has heard from, at /bench/readers, and the page a phone opens from a
// reader's own one-time code, at /setUp/{code}. A phone does not trust the stand-in's own certificate, so
// these are the only things on a plain port, and never the API.
package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"errors"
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

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/internal/standin"
)

// firstScene is the scene the program plays as it starts. Its bench page and the scene cards change
// it while it runs.
const firstScene = "frontDoor"

// started is what the program runs with, read from its flags.
type started struct {
	options                      standin.Options
	listen, folder, names, pages string
	offers                       string
}

// read reads the flags and checks them. The error says in plain words what is wrong.
func read(args []string) (started, error) {
	flags := flag.NewFlagSet("standInServer", flag.ContinueOnError)
	listen := flags.String("listen", "127.0.0.1:8443", "the address to answer on")
	folder := flags.String("folder", "standInServer", "where the stand-in's certificate is kept")
	names := flags.String("names", "localhost,127.0.0.1", "the names and addresses the reader calls it by")
	releases := flags.String("releases", "", "a folder of releases, one folder for each version holding its program and statement")
	offers := flags.String("offers", "", "the version every reader is told to run, from -releases")
	pages := flags.String("pages", "", "an address for the bench's pages on a plain port, such as :8080, for a phone")
	setUpLink := flags.String("setUpLink", "", "the start of the link a reader shows with its one-time code, such as http://192.0.2.1:8080; the stand-in's own address when left out")
	codeSeconds := flags.Int("codeSeconds", 600, "how long a one-time code is good for")
	address := flags.String("address", "", "the address a reader reaches this stand-in at, such as https://localhost:8443, which its set-up page puts after the set-up code; with none, the page shows the code alone")
	demonstrating := flags.String("demonstration", "", "start by telling the reader to play this demonstration, for two hours: "+strings.Join(demonstration.Names(), ", "))
	if err := flags.Parse(args); err != nil {
		return started{}, err
	}
	if *demonstrating != "" {
		if _, ok := demonstration.Find(*demonstrating); !ok {
			return started{}, fmt.Errorf("there is no demonstration %q: the demonstrations are %s", *demonstrating, strings.Join(demonstration.Names(), ", "))
		}
	}
	if *address != "" {
		if _, err := core.ServerAddress(*address); err != nil {
			return started{}, fmt.Errorf("-address %q is not a server's address a set-up code can carry: %w", *address, err)
		}
	}
	if *offers != "" && *releases == "" {
		return started{}, fmt.Errorf("-offers needs -releases, the folder its files are in")
	}
	if *setUpLink == "" {
		_, port, _ := net.SplitHostPort(*listen)
		*setUpLink = "https://" + net.JoinHostPort(strings.Split(*names, ",")[0], port)
	}
	return started{
		options: standin.Options{
			Releases: *releases, Offers: *offers, SetUpLink: *setUpLink, CodeSeconds: *codeSeconds, Address: *address,
			Demonstration: *demonstrating,
		},
		listen: *listen, folder: *folder, names: *names, pages: *pages, offers: *offers,
	}, nil
}

// serve makes the stand-in its flags describe, playing the first scene.
func (s started) serve(log *slog.Logger) (*standin.Server, error) {
	s.options.Log = log
	stand := standin.New(s.options)
	if err := stand.Play(firstScene); err != nil {
		return nil, err
	}
	return stand, nil
}

func main() {
	log := slog.New(slog.NewTextHandler(os.Stdout, nil))
	run, err := read(os.Args[1:])
	if errors.Is(err, flag.ErrHelp) {
		os.Exit(0)
	}
	if err != nil {
		log.Error("the stand-in server could not start", "error", err)
		os.Exit(2)
	}
	if run.options.Releases != "" {
		if err := os.MkdirAll(run.options.Releases, 0o755); err != nil {
			log.Error("the stand-in server could not start", "error", fmt.Errorf("making the folder of releases: %w", err))
			os.Exit(1)
		}
	}
	stand, err := run.serve(log)
	if err != nil {
		log.Error("the stand-in server could not start", "error", err)
		os.Exit(2)
	}
	listen, folder, names, pages, setUpLink := run.listen, run.folder, run.names, run.pages, run.options.SetUpLink
	if pages != "" {
		plain := &http.Server{Addr: pages, Handler: stand.PagesHandler(), ReadHeaderTimeout: 5 * time.Second}
		go func() {
			log.Info("the bench's pages are on a plain port, for a phone", "address", pages, "presenter", "/bench", "setUpCode", "/bench/hardware", "readers", "/bench/readers", "setUp", setUpLink+"/setUp/{code}")
			if err := plain.ListenAndServe(); err != nil {
				log.Error("the bench's pages stopped", "error", err)
			}
		}()
	}

	toggles := make(chan os.Signal, 1)
	signal.Notify(toggles, syscall.SIGUSR1)
	go func() {
		for range toggles {
			stand.ToggleService()
		}
	}()

	certificate, key, err := certificateIn(folder, strings.Split(names, ","))
	if err != nil {
		log.Error("the stand-in server could not make its certificate", "error", err)
		os.Exit(1)
	}
	server := &http.Server{Addr: listen, Handler: stand.Handler(), ReadHeaderTimeout: 5 * time.Second}
	authority := filepath.Join(folder, "authority.pem")
	log.Info("the stand-in server is answering", "address", listen, "scene", firstScene, "demonstration", run.options.Demonstration, "offers", run.offers, "authority", authority)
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
		path    string
		pemType string
		bytes   []byte
		mode    os.FileMode
	}{
		{filepath.Join(folder, "authority.pem"), "CERTIFICATE", authorityBytes, 0o644},
		{certificate, "CERTIFICATE", serverBytes, 0o644},
		{key, "EC PRIVATE KEY", serverKeyBytes, 0o600},
	}
	for _, file := range files {
		encoded := pem.EncodeToMemory(&pem.Block{Type: file.pemType, Bytes: file.bytes})
		if err := os.WriteFile(file.path, encoded, file.mode); err != nil {
			return "", "", fmt.Errorf("saving %s: %w", file.path, err)
		}
	}
	return certificate, key, nil
}
