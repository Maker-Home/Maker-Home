// Package paths holds the address of every call the reader makes to the server, in one place. The
// reader's caller and the stand-in server both take them from here, so a path that changes changes
// once.
//
// Every address here is the server's but Hook, which is the reader's own.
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

	// Hook is the one path the reader takes the server's hook at, on its own port: the server's call to
	// the reader, the other way from all the rest.
	Hook = "/hook"
)
