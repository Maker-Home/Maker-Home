package main

import (
	"bufio"
	"fmt"
	"os"
	"syscall"
	"unsafe"
)

// readQuietly reads one line from standard input. Where it is a terminal, what is typed is not shown
// while it is typed, so a key is never on the screen of whoever runs the command.
func readQuietly(in *os.File) (string, error) {
	var was syscall.Termios
	if _, _, errno := syscall.Syscall(syscall.SYS_IOCTL, in.Fd(), syscall.TCGETS, uintptr(unsafe.Pointer(&was))); errno == 0 {
		quiet := was
		quiet.Lflag &^= syscall.ECHO
		if _, _, errno := syscall.Syscall(syscall.SYS_IOCTL, in.Fd(), syscall.TCSETS, uintptr(unsafe.Pointer(&quiet))); errno == 0 {
			defer syscall.Syscall(syscall.SYS_IOCTL, in.Fd(), syscall.TCSETS, uintptr(unsafe.Pointer(&was)))
		}
	}
	return readLine(in)
}

// ownLikeFolder gives a file the owner and group of the folder it is in, the account the service runs
// as, so a key saved by an admin who ran set-up with more rights than that account still belongs to it,
// and only it can read it. Run as the account, as it is meant to be, it changes nothing.
func ownLikeFolder(path, folder string) error {
	if os.Geteuid() != 0 {
		return nil
	}
	info, err := os.Stat(folder)
	if err != nil {
		return fmt.Errorf("reading who owns %s: %w", folder, err)
	}
	owner, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return nil
	}
	if err := os.Chown(path, int(owner.Uid), int(owner.Gid)); err != nil {
		return fmt.Errorf("giving %s to the program's user: %w", path, err)
	}
	return nil
}

// readLine reads one line, less its line ending, of at most 1024 characters.
func readLine(in *os.File) (string, error) {
	scanner := bufio.NewScanner(in)
	scanner.Buffer(make([]byte, 1024), 1024)
	if !scanner.Scan() {
		if err := scanner.Err(); err != nil {
			return "", fmt.Errorf("reading the key: %w", err)
		}
		return "", fmt.Errorf("reading the key: nothing was typed")
	}
	return scanner.Text(), nil
}
