// Package screens is what the wall display shows: the layouts a screen on the Hardware page can name,
// each registered by its name with one file and one template of its own, the program's own screens,
// the board that holds what is shown now, and the loop that reads the server and sets it.
package screens

import (
	"bytes"
	"context"
	"embed"
	"encoding/json"
	"fmt"
	"html/template"
	"strings"
	"sync"
	"time"

	"makerhome/referenceWallDisplay/internal/server"
)

// Fresh is how long what a layout read may be shown. A layout that clears drops what it read once its
// last good read is this old, by the monotonic clock.
const Fresh = 300 * time.Second

//go:embed templates
var templateFiles embed.FS

// Source is the server's reads a layout draws from.
type Source interface {
	Presences(ctx context.Context) ([]server.Presence, error)
	PresencePhoto(ctx context.Context, address string) (server.Picture, error)
	Sessions(ctx context.Context, from, until string) ([]server.Session, error)
}

// Layout is a screen the server can name for the display.
type Layout interface {
	// Read reads what the layout draws, at the moment now in the device's time zone, and answers what
	// its template is given as Body. A picture it draws is held in photos.
	Read(ctx context.Context, from Source, now time.Time, photos *Pictures) (any, error)
	// Clears says whether what it read is about people, and so dropped once it is Fresh old.
	Clears() bool
}

// registered is a layout with its template.
type registered struct {
	layout   Layout
	template *template.Template
}

var (
	layouts = map[string]registered{}
	ownPage = mustParse("own.html")
)

// register adds a layout under the name the server sends for it, drawn with its template file.
func register(name string, layout Layout, file string) {
	if _, taken := layouts[name]; taken {
		panic("two layouts are named " + name)
	}
	layouts[name] = registered{layout: layout, template: mustParse(file)}
}

// Known says whether a layout of that name is registered.
func Known(name string) bool {
	_, ok := layouts[name]
	return ok
}

// mustParse makes the page's frame with one screen's template in it.
func mustParse(file string) *template.Template {
	return template.Must(template.New("page").ParseFS(templateFiles, "templates/page.html", "templates/parts.html", "templates/"+file))
}

// Own is one of the program's own screens: a few large words and a line or two under them, with
// nothing of anyone.
type Own struct {
	Title string
	Lines []string
}

// The program's own screens.
var (
	Starting       = Own{Title: "Starting", Lines: []string{"Waiting for the clock to be set"}}
	CannotReach    = Own{Title: "Cannot reach the server", Lines: []string{"It keeps trying by itself. Check the display's network cable or Wi-Fi"}}
	NetworkRefused = Own{Title: "Not allowed from this network", Lines: []string{"Check that the display is on the building's own network"}}
	ScreenRefused  = Own{Title: "This screen is not allowed for this display", Lines: []string{"Choose another screen for it on the Hardware page"}}
)

// NotSetUp is the screen of a display with no key, with the device's own address.
func NotSetUp(address string) Own {
	where := "Its address: " + address
	if address == "" {
		where = "No network: check the cable or Wi-Fi"
	}
	return Own{Title: "Not set up", Lines: []string{"Add it on the Hardware page as a wall display, then run its set-up command with the key", where}}
}

// NoScreen is the screen of a display the Hardware page chose no screen for.
func NoScreen(name string) Own {
	return Own{Title: "No screen chosen", Lines: []string{name}}
}

// Unknown is the screen for a web page address the display does not take.
func Unknown(what string) Own {
	return Own{Title: "Unknown screen", Lines: []string{what}}
}

// NoSite is the screen of a display whose screen is a page of the site, with no site in its settings.
func NoSite(name string) Own {
	return Own{Title: "No site set for this display", Lines: []string{"Set the site in the display's settings, or choose another screen for it on the Hardware page", name}}
}

// Opening is the screen the program's page shows while the browser is sent to another address, which
// it names with no query, since whoever stands near reads it.
func Opening(address string) Own {
	return Own{Title: "Opening the page", Lines: []string{server.Shown(address)}}
}

// CannotReachPage is the screen of a page that has not answered, with its address and no query.
func CannotReachPage(address string) Own {
	return Own{Title: "Cannot reach the page", Lines: []string{"It keeps trying by itself.", server.Shown(address)}}
}

// Board holds what the display shows now, and draws it. The loop sets it and the page draws it, each
// from its own goroutine.
type Board struct {
	// Photos holds the photos the who's here screen draws.
	Photos Pictures
	// Now is the clock, time.Now where it is nil. Its readings carry the monotonic clock.
	Now func() time.Time
	// Zone is the time zone the board says a time in until the organization's is read, and time.Local
	// where it is nil.
	Zone *time.Location

	mu      sync.Mutex
	org     server.Organization
	logo    *server.Picture
	notices []server.Announcement
	shown   shown
	key     string
	version uint64
}

// shown is the screen on show: one of the program's own, or a layout with what it last read.
type shown struct {
	own     *Own
	layout  string
	data    any
	name    string
	readAt  time.Time
	cleared bool
}

// ShowOwn puts one of the program's own screens on show. name is the hardware's, for the heading bar,
// and empty where it is not known.
func (b *Board) ShowOwn(own Own, name string) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.shown = shown{own: &own, name: name}
	b.Photos.Clear()
}

// ShowLayout puts a layout on show with what it read just now.
func (b *Board) ShowLayout(layout string, data any, name string) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.shown = shown{layout: layout, data: data, name: name, readAt: b.now()}
}

// SetOrganization sets the organization's name and logo as the server gives them; logo is nil where
// it has none or where it could not be read.
func (b *Board) SetOrganization(org server.Organization, logo *server.Picture) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if logo == nil {
		org.LogoID = ""
	}
	b.org, b.logo = org, logo
}

// SetAnnouncements sets the current announcements shown to everyone.
func (b *Board) SetAnnouncements(notices []server.Announcement) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.notices = notices
}

// HeldLogo is the logo the board holds where its id is id, and nil otherwise.
func (b *Board) HeldLogo(id string) *server.Picture {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.logo == nil || b.org.LogoID != id {
		return nil
	}
	return b.logo
}

// Picture is a picture the page shows, by its address on the page: the logo at /logo/<id> and a photo
// at /pictures/<id>.
func (b *Board) Picture(path string) (string, []byte, bool) {
	if id, ok := strings.CutPrefix(path, "/pictures/"); ok {
		picture, held := b.Photos.Get(id)
		return picture.Type, picture.Bytes, held
	}
	if id, ok := strings.CutPrefix(path, "/logo/"); ok {
		b.mu.Lock()
		defer b.mu.Unlock()
		if b.logo != nil && id == b.org.LogoID {
			return b.logo.Type, b.logo.Bytes, true
		}
	}
	return "", nil, false
}

// pageData is what the page's frame and a screen's template are given.
type pageData struct {
	Heading string
	// Logo is the page's address of the organization's logo, empty for none.
	Logo string
	// Announcements are the current announcements shown to everyone, drawn at the top of a screen
	// the server chose.
	Announcements []server.Announcement
	Foot          string
	Own           *Own
	Body          any
	Since         string
	Version       uint64 `json:"-"`
	Drawn         string `json:"-"`
}

// Draw draws the whole page as it is now, and answers it with its version.
func (b *Board) Draw() ([]byte, uint64, error) {
	b.mu.Lock()
	data, page := b.current()
	b.mu.Unlock()
	var out bytes.Buffer
	if err := page.ExecuteTemplate(&out, "page", data); err != nil {
		return nil, 0, fmt.Errorf("drawing the page: %w", err)
	}
	return out.Bytes(), data.Version, nil
}

// Version is a number that rises whenever what the page would draw changes.
func (b *Board) Version() uint64 {
	b.mu.Lock()
	defer b.mu.Unlock()
	data, _ := b.current()
	return data.Version
}

// current is what the page draws now, with the template it is drawn with. A layout that clears drops
// what it read once its last good read is Fresh old, for good, and says since when it is not updated.
// The version rises when anything drawn but the moment it was drawn changes. The caller holds mu.
func (b *Board) current() (pageData, *template.Template) {
	now := b.now()
	s := &b.shown
	data := pageData{Heading: b.org.Name, Drawn: b.clock(now, now)}
	if data.Heading == "" {
		data.Heading = s.name
	}
	if b.logo != nil {
		data.Logo = "/logo/" + b.org.LogoID
	}
	if s.own == nil {
		data.Announcements = b.notices
	}
	page := ownPage
	switch {
	case s.own != nil:
		data.Own = s.own
	case !Known(s.layout):
		// Nothing has been shown yet: the program is starting, and its clock may not be set.
		data.Own = &Starting
	default:
		entry := layouts[s.layout]
		page = entry.template
		if entry.layout.Clears() && !s.cleared && now.Sub(s.readAt) >= Fresh {
			s.data, s.cleared = nil, true
			b.Photos.Clear()
		}
		data.Body = s.data
		if s.cleared {
			data.Since = "Not updated since " + b.clock(s.readAt, now)
		}
		data.Foot = "Updated " + b.clock(s.readAt, now)
	}
	key, err := json.Marshal(data)
	if err != nil {
		key = []byte(fmt.Sprintf("%#v", data))
	}
	if b.version == 0 {
		// The first version is the moment the program started, so a restarted program never draws at
		// a number an open page was drawn at before.
		b.version = uint64(time.Now().UnixNano())
	}
	if string(key) != b.key {
		b.key = string(key)
		b.version++
	}
	data.Version = b.version
	return data, page
}

// now is the board's clock.
func (b *Board) now() time.Time {
	if b.Now == nil {
		return time.Now()
	}
	return b.Now()
}

// zone is the time zone the board says a time in: the organization's once it is read. The caller holds
// mu.
func (b *Board) zone() *time.Location {
	switch {
	case b.org.Zone != nil:
		return b.org.Zone
	case b.Zone != nil:
		return b.Zone
	default:
		return time.Local
	}
}

// timeZone is the time zone the board says a time in, for a layout's read.
func (b *Board) timeZone() *time.Location {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.zone()
}

// clock is a moment as the wall reads it: its time, with its day before it where it is not today.
func (b *Board) clock(at, now time.Time) string {
	at, now = at.In(b.zone()), now.In(b.zone())
	if at.Format(time.DateOnly) == now.Format(time.DateOnly) {
		return at.Format("3:04 PM")
	}
	return at.Format("Monday, January 2, 3:04 PM")
}
