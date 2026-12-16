package server

import (
	"context"
	"fmt"
	"io"
	"makerhome/referenceWallDisplay/internal/ids"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// PictureLimit is the most of a picture that is read: a photo the server takes is at most 10 MB.
const PictureLimit = 10 << 20

// Picture is a picture the program serves to its page: its bytes and their type.
type Picture struct {
	Type  string
	Bytes []byte
}

// The types of picture the page shows, by the type the bytes are sniffed as.
var pictureTypes = map[string]bool{"image/png": true, "image/jpeg": true, "image/webp": true, "image/gif": true}

// Organization is the part of the organization the display reads: its name and the id of its logo, empty
// where it has none, which the heading bar draws, and its time zone, nil where it names none the device
// knows, which every time the display says is said in.
type Organization struct {
	Name   string
	LogoID string
	Zone   *time.Location
}

// Organization reads the organization, readOrganization (GET /api/v1/organization), which is public.
func (c *Client) Organization(ctx context.Context) (Organization, error) {
	var answer struct {
		Name     string `json:"name"`
		TimeZone string `json:"timeZone"`
		Logo     *struct {
			ID string `json:"id"`
		} `json:"logo"`
	}
	if err := c.get(ctx, pathOrg, nil, answerLimit, &answer); err != nil {
		return Organization{}, err
	}
	org := Organization{Name: Clean(answer.Name)}
	if answer.Logo != nil && isID(answer.Logo.ID) {
		org.LogoID = answer.Logo.ID
	}
	if answer.TimeZone != "" {
		if zone, err := time.LoadLocation(answer.TimeZone); err == nil {
			org.Zone = zone
		}
	}
	return org, nil
}

// Logo reads the organization's logo by its id, readOrganizationLogo.
func (c *Client) Logo(ctx context.Context, id string) (Picture, error) {
	return c.picture(ctx, pathLogos, id)
}

// PresencePhoto reads the photo the roster shows of a person at the address the roster gave,
// readPresencePhoto. Only an address of the server's own photos is read, so the key is never sent anywhere
// else.
func (c *Client) PresencePhoto(ctx context.Context, address string) (Picture, error) {
	if _, ok := c.photoID(address); !ok {
		return Picture{}, fmt.Errorf("the address %q is not one of the server's photos", address)
	}
	return c.fetch(ctx, pathPhotos, address)
}

// photoID is the id of the photo's file an address of readPresencePhoto names, and whether the address is
// one: this display's server (SameServer), the operation's path, and an id, with nothing after it but a query.
func (c *Client) photoID(address string) (string, bool) {
	parsed, err := url.Parse(address)
	if err != nil || parsed.User != nil || parsed.Fragment != "" {
		return "", false
	}
	// The scheme, host and port are compared with each scheme's default port filled in on both sides, so
	// https://server.example and https://server.example:443 are one server.
	server, err := url.Parse(c.server)
	if err != nil || !SameServer(address, c.server) {
		return "", false
	}
	id, found := strings.CutPrefix(parsed.EscapedPath(), strings.TrimRight(server.EscapedPath(), "/")+pathPhotos)
	if !found || !isID(id) {
		return "", false
	}
	return id, true
}

// picture reads one picture by its id under a path.
func (c *Client) picture(ctx context.Context, path, id string) (Picture, error) {
	if !isID(id) {
		return Picture{}, fmt.Errorf("the picture's id %q is not an id", id)
	}
	return c.fetch(ctx, path, c.server+path+id)
}

// fetch reads one picture at an address on the server, path naming it in an error. Its type is sniffed
// from its bytes, never taken from the answer, and a picture of any other type than the page shows is
// refused.
func (c *Client) fetch(ctx context.Context, path, address string) (Picture, error) {
	request, err := http.NewRequestWithContext(withPin(ctx, c.pin), http.MethodGet, address, nil)
	if err != nil {
		return Picture{}, fmt.Errorf("making the request for %s: %w", path, err)
	}
	request.Header.Set("MH-Integration-Key", c.key)
	request.Header.Set("User-Agent", c.agent)
	response, err := c.http.Do(request)
	if err != nil {
		return Picture{}, unreachable(err)
	}
	if err := c.pinHeld(response); err != nil {
		return Picture{}, err
	}
	defer response.Body.Close()
	if response.StatusCode < 200 || response.StatusCode > 299 {
		return Picture{}, refused(response)
	}
	body, err := io.ReadAll(io.LimitReader(response.Body, PictureLimit+1))
	if err != nil {
		return Picture{}, fmt.Errorf("reading the picture from %s: %w", path, err)
	}
	if len(body) > PictureLimit {
		return Picture{}, fmt.Errorf("the picture from %s is larger than %d bytes", path, PictureLimit)
	}
	kind := http.DetectContentType(body)
	if !pictureTypes[kind] {
		return Picture{}, fmt.Errorf("the picture from %s is %s, which the page does not show", path, kind)
	}
	return Picture{Type: kind, Bytes: body}, nil
}

// isID is whether a text has the form of an id the API gives, letters and digits alone, ids.Length of
// them, so it can stand in a path and an address on the page as it is.
func isID(text string) bool {
	if len(text) != ids.Length {
		return false
	}
	return strings.IndexFunc(text, func(r rune) bool {
		return (r < 'a' || r > 'z') && (r < 'A' || r > 'Z') && (r < '0' || r > '9')
	}) < 0
}
