package server

import (
	"context"
	"fmt"
	"io"
	"net/http"
	"strings"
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

// Organization is the part of the organization the heading bar draws: its name, and the id of its logo,
// empty where it has none.
type Organization struct {
	Name   string
	LogoID string
}

// Organization reads the organization, readOrganization (GET /api/v1/organization), which is public.
func (c *Client) Organization(ctx context.Context) (Organization, error) {
	var answer struct {
		Name string `json:"name"`
		Logo *struct {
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
	return org, nil
}

// Logo reads the organization's logo by its id, readOrganizationLogo.
func (c *Client) Logo(ctx context.Context, id string) (Picture, error) {
	return c.picture(ctx, pathLogos, id)
}

// PresencePhoto reads the photo the roster shows of a person by its id, readPresencePhoto.
func (c *Client) PresencePhoto(ctx context.Context, id string) (Picture, error) {
	return c.picture(ctx, pathPhotos, id)
}

// picture reads one picture by its id under a path. Its type is sniffed from its bytes, never taken from
// the answer, and a picture of any other type than the page shows is refused.
func (c *Client) picture(ctx context.Context, path, id string) (Picture, error) {
	if !isID(id) {
		return Picture{}, fmt.Errorf("the picture's id %q is not an id", id)
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, c.server+path+id, nil)
	if err != nil {
		return Picture{}, fmt.Errorf("making the request for %s: %w", path, err)
	}
	request.Header.Set("MH-Integration-Key", c.key)
	request.Header.Set("User-Agent", c.agent)
	response, err := c.http.Do(request)
	if err != nil {
		return Picture{}, unreachable(err)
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

// isID is whether a text has the form of an id the API gives, letters and digits alone, 22 to 64 of
// them, so it can stand in a path and an address on the page as it is.
func isID(text string) bool {
	if len(text) < 22 || len(text) > 64 {
		return false
	}
	return strings.IndexFunc(text, func(r rune) bool {
		return (r < 'a' || r > 'z') && (r < 'A' || r > 'Z') && (r < '0' || r > '9')
	}) < 0
}
