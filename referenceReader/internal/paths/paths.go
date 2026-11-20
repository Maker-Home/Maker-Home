// Package paths holds the address of every call the reader makes to the server, in one place. The
// reader's caller and the stand-in server both take them from here, so a path that changes changes
// once.
//
// The state read, the access check, ending a session, handing in a set-up code and the health report
// are the server's own. The rest are the reader's guesses, marked so, until the server names them.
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
	// HardwareKeys takes a set-up code the server showed and answers the hardware's key. It is public:
	// it is called with no key.
	HardwareKeys = "/api/v1/hardwareKeys"
	// Health is the health report, the faults a reader states. The server builds it later, and answers
	// not found until then.
	Health = "/api/v1/hardware/current/health"

	// Release is the question of which version to run. The server has named no path for it: to
	// confirm.
	Release = "/api/v1/hardware/current/release"
	// ReleaseFiles is where a version's files are fetched, as ReleaseFiles + version + "/statement" or
	// "/program". To confirm.
	ReleaseFiles = "/api/v1/hardware/current/releases/"
	// SetUpRequests is the reader's own way to be set up, by a code it shows: the reader tells the
	// server its code here, and claims its key at SetUpRequests + code + "/claim". The server does not
	// have it. To confirm.
	SetUpRequests = "/api/v1/hardwareKeys/requests"
)
