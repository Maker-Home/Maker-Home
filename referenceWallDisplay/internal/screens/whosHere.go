package screens

import (
	"context"
	"fmt"
	"strings"
	"time"
	"unicode"

	"makerhome/referenceWallDisplay/internal/server"
)

// whosHere is who is in the building: the heading, how many, and each person as a tile with their photo,
// or their initials where the roster shows no photo of them, in the order the server answers them. A
// roster too long for tiles is drawn as names in columns. It is about people, so what it read is
// cleared once it is Fresh old, and their photos with it.
type whosHere struct{}

func init() { register("whosHere", whosHere{}, "whosHere.html") }

// MostTiles is the most people drawn as tiles; a longer roster is drawn as names alone.
const MostTiles = 60

// whosHereData is what its template draws.
type whosHereData struct {
	Count  string
	People []person
	// Size is how large each tile is drawn, by how many people there are: large, medium, small, or
	// names where there are more than MostTiles.
	Size string
}

// person is one person as a tile: their name, their initials, and the page's address of their photo,
// empty where it shows none.
type person struct {
	Name     string
	Initials string
	Photo    string
}

// Read reads every page of who is in the building, and the photo of each person the roster shows one
// of, held in photos by its id.
func (whosHere) Read(ctx context.Context, from Source, _ time.Time, photos *Pictures) (any, error) {
	people, err := from.Presences(ctx)
	if err != nil {
		return nil, fmt.Errorf("reading who is in the building: %w", err)
	}
	data := whosHereData{Count: count(len(people)), Size: size(len(people))}
	var ids []string
	addresses := map[string]string{}
	if data.Size != "names" {
		for _, one := range people {
			if one.PhotoID != "" {
				ids = append(ids, one.PhotoID)
				addresses[one.PhotoID] = one.PhotoURL
			}
		}
	}
	held := photos.Fetch(ctx, ids, func(ctx context.Context, id string) (server.Picture, error) {
		return from.PresencePhoto(ctx, addresses[id])
	})
	for _, one := range people {
		shown := person{Name: one.Name, Initials: initials(one.Name)}
		if held[one.PhotoID] {
			shown.Photo = "/pictures/" + one.PhotoID
		}
		data.People = append(data.People, shown)
	}
	return data, nil
}

// size is how large the tiles are drawn for a number of people.
func size(people int) string {
	switch {
	case people <= 8:
		return "large"
	case people <= 24:
		return "medium"
	case people <= MostTiles:
		return "small"
	}
	return "names"
}

// initials are the first letters of a name's first and last words, in capitals.
func initials(name string) string {
	words := strings.FieldsFunc(name, func(r rune) bool { return !unicode.IsLetter(r) && !unicode.IsDigit(r) })
	if len(words) == 0 {
		return "?"
	}
	first := []rune(words[0])[:1]
	if len(words) == 1 {
		return strings.ToUpper(string(first))
	}
	last := []rune(words[len(words)-1])[:1]
	return strings.ToUpper(string(first) + string(last))
}

// Clears is true: names are never left on the wall.
func (whosHere) Clears() bool { return true }

// count is how many people, in words.
func count(people int) string {
	switch people {
	case 0:
		return "Nobody has scanned in"
	case 1:
		return "1 person"
	}
	return fmt.Sprintf("%d people", people)
}
