// Package paths holds the address of every call the reader makes to the server, in one place. The
// reader's caller and the stand-in server both take them from here, so a path that changes changes
// once.
//
// Every address here is the server's own but the health report's, which the server builds later.
package paths

const (
	// Check is the access check (ACC-8).
	Check = "/api/v1/access/check"
	// ToolSessions and ToolSessionEndSuffix are ending a tool's session, POST with the session's id
	// between the two parts. The address is the server's own.
	ToolSessions         = "/api/v1/toolSessions/"
	ToolSessionEndSuffix = "/end"
	// State is the read of who is calling, the heartbeat: the key's own state and its hardware.
	State = "/api/v1/integrationKeys/current"
	// Health is the health report, the faults a reader states. The server builds it later, and answers
	// not found until then.
	Health = "/api/v1/hardware/current/health"

	// ReleaseFiles, StatementSuffix and ProgramSuffix are the two reads of the release the server orders
	// this reader to run, GET with its version between the parts: ReleaseFiles + version +
	// StatementSuffix, and ReleaseFiles + version + ProgramSuffix. The state read names the version.
	ReleaseFiles    = "/api/v1/hardware/current/releases/"
	StatementSuffix = "/statement"
	ProgramSuffix   = "/program"
)
