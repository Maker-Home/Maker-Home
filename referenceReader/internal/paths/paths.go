// Package paths holds the address of every call the reader makes to the server, in one place. The
// reader's caller and the stand-in server both take them from here, so a path that changes changes
// once.
//
// The state read, which also checks a key scanned at a reader that is not set up, the access check,
// ending a session and the health report are the server's own. The rest are the reader's guesses, marked so, until the server names them.
package paths

const (
	// Check is the access check (ACC-8).
	Check = "/api/v1/access/check"
	// ToolSessions and ToolSessionEndSuffix are ending a tool's session, PUT with the session's id
	// between the two parts. The address is the server's own.
	ToolSessions         = "/api/v1/toolSessions/"
	ToolSessionEndSuffix = "/end"
	// State is the read of who is calling, the heartbeat: the key's own state and its hardware.
	State = "/api/v1/integrationKeys/current"
	// Health is the health report, the faults a reader states. The server builds it later, and answers
	// not found until then.
	Health = "/api/v1/hardware/current/health"

	// Release is the question of which version to run. The server has named no path for it: to
	// confirm.
	Release = "/api/v1/hardware/current/release"
	// ReleaseFiles is where a version's files are fetched, as ReleaseFiles + version + "/statement" or
	// "/program". To confirm.
	ReleaseFiles = "/api/v1/hardware/current/releases/"
)
