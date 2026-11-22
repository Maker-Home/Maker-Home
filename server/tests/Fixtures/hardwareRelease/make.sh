#!/bin/sh
# Makes the statements and the public key in this folder again, with the reader's own code, from
# release.key, the fixed seed in the reader's private key form, and program, a stand-in for a reader's
# program. Run from anywhere; it needs Go.
#
#   forward.statement   release 0.4.0, which moves forward
#   back.statement      release 0.3.0, which goes back from 0.4.0
#   release.pub         the public half, as a reader installs it
set -eu
here=$(cd "$(dirname "$0")" && pwd)
cd "$here/../../../../referenceReader"
go run ./cmd/signRelease sign -key "$here/release.key" -version 0.4.0 -out "$here/forward.statement" "$here/program"
go run ./cmd/signRelease sign -key "$here/release.key" -version 0.3.0 -backFrom 0.4.0 -out "$here/back.statement" "$here/program"
REMAKE_RELEASE_FIXTURE=1 go test ./internal/release -run TestTheServersFixture -count=1
