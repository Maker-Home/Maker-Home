// signRelease is the tool for whoever signs the reader's releases. It never runs on a reader.
//
//	signRelease keys -out folder                          make a key pair: release.key, kept secret,
//	                                                      and release.pub, which goes on every reader
//	signRelease sign -key release.key -version 0.3.0 [-backFrom 0.4.0] -out statement program
//	                                                      write the signed statement for a program
//	signRelease check -key release.pub -statement statement program
//	                                                      check a program against its statement
//
// backFrom is only for going back: it lets an older release replace that one newer version.
package main

import (
	"crypto/ed25519"
	"crypto/rand"
	"flag"
	"fmt"
	"os"
	"path/filepath"

	"makerhome/referenceReader/internal/release"
)

func main() {
	if err := run(os.Args[1:]); err != nil {
		fmt.Fprintln(os.Stderr, "signRelease:", err)
		os.Exit(1)
	}
}

func run(args []string) error {
	if len(args) == 0 {
		return fmt.Errorf("say keys, sign or check")
	}
	flags := flag.NewFlagSet(args[0], flag.ExitOnError)
	out := flags.String("out", "", "for keys, the folder; for sign, the statement's file")
	keyFile := flags.String("key", "", "for sign, release.key; for check, release.pub")
	version := flags.String("version", "", "for sign, the release's version, numbers with dots")
	backFrom := flags.String("backFrom", "", "for sign, the one newer version this release may replace")
	statementFile := flags.String("statement", "", "for check, the statement's file")
	_ = flags.Parse(args[1:])
	switch args[0] {
	case "keys":
		if *out == "" {
			return fmt.Errorf("-out is the folder the keys are written to")
		}
		public, private, err := ed25519.GenerateKey(rand.Reader)
		if err != nil {
			return fmt.Errorf("making the keys: %w", err)
		}
		secret := filepath.Join(*out, "release.key")
		if _, err := os.Stat(secret); err == nil {
			return fmt.Errorf("%s is already there, and is not overwritten", secret)
		}
		if err := os.WriteFile(secret, release.EncodePrivate(private), 0o600); err != nil {
			return fmt.Errorf("writing the private key: %w", err)
		}
		if err := os.WriteFile(filepath.Join(*out, "release.pub"), release.EncodePublic(public), 0o644); err != nil {
			return fmt.Errorf("writing the public key: %w", err)
		}
		fmt.Println("made", secret, "(keep it secret, and never put it on a reader) and", filepath.Join(*out, "release.pub"))
	case "sign":
		if *keyFile == "" || *out == "" || flags.NArg() != 1 {
			return fmt.Errorf("sign needs -key, -version, -out and the program")
		}
		text, err := os.ReadFile(*keyFile)
		if err != nil {
			return fmt.Errorf("reading the key: %w", err)
		}
		private, err := release.PrivateKey(text)
		if err != nil {
			return err
		}
		program, err := os.Open(flags.Arg(0))
		if err != nil {
			return fmt.Errorf("opening the program: %w", err)
		}
		defer program.Close()
		statement, err := release.Sign(program, *version, *backFrom, private)
		if err != nil {
			return err
		}
		if err := os.WriteFile(*out, statement, 0o644); err != nil {
			return fmt.Errorf("writing the statement: %w", err)
		}
		fmt.Printf("signed %s as %s in %s\n", flags.Arg(0), *version, *out)
	case "check":
		if *keyFile == "" || *statementFile == "" || flags.NArg() != 1 {
			return fmt.Errorf("check needs -key, -statement and the program")
		}
		text, err := os.ReadFile(*keyFile)
		if err != nil {
			return fmt.Errorf("reading the key: %w", err)
		}
		public, err := release.PublicKey(text)
		if err != nil {
			return err
		}
		signed, err := os.ReadFile(*statementFile)
		if err != nil {
			return fmt.Errorf("reading the statement: %w", err)
		}
		statement, err := release.Read(signed, public)
		if err != nil {
			return err
		}
		program, err := os.Open(flags.Arg(0))
		if err != nil {
			return fmt.Errorf("opening the program: %w", err)
		}
		defer program.Close()
		if err := statement.Matches(program); err != nil {
			return err
		}
		fmt.Printf("%s is release %s, signed by this key\n", flags.Arg(0), statement.Version)
		if statement.BackFrom != "" {
			fmt.Printf("it may replace %s, which is newer\n", statement.BackFrom)
		}
	default:
		return fmt.Errorf("%q is not keys, sign or check", args[0])
	}
	return nil
}
