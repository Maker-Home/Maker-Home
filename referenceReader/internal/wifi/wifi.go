// Package wifi is a Wi-Fi network as the Hardware page puts it beside a key, for a device with no
// keyboard: the standard Wi-Fi code that phones and routers use, read and checked, the file the reader
// hands it to root in, and the arguments of the NetworkManager command that root runs to join it.
//
// The reader never joins a network itself, since it runs as its own user with no power over the
// computer's network. It writes the network to Pending in its own folder, and the step makerhome-wifi,
// run as root by a path unit when that file appears, reads it, checks it again, saves it with nmcli as
// the one network profile the reader owns, brings it up, and removes the file. A password is never
// logged or shown, here or there.
package wifi

import (
	"encoding/json"
	"errors"
	"fmt"
	"strings"
	"unicode"
	"unicode/utf8"
)

// Prefix is how the standard Wi-Fi code begins.
const Prefix = "WIFI:"

// Pending is the file in the reader's own folder that hands a network to root. It holds a Network as
// JSON, readable by its owner alone, and root removes it once it has acted on it.
const Pending = "wifi"

// Profile is the name of the one NetworkManager profile the reader's network is saved as. A new network
// replaces it, so a reader keeps one network of its own beside any the Pi was given by hand.
const Profile = "makerhome-wifi"

// Security is how a network is secured, as the Wi-Fi code's T field names it.
type Security string

// The securities a network may have. WPA covers WPA and WPA2 with a passphrase, and WPA3 where the
// network also offers WPA2; SAE is WPA3 alone.
const (
	WPA  Security = "WPA"
	SAE  Security = "SAE"
	WEP  Security = "WEP"
	Open Security = "nopass"
)

// Network is one Wi-Fi network: its name, its security, its password, empty for an open one, and
// whether it is hidden, which a device must then ask for by name.
type Network struct {
	SSID     string   `json:"ssid"`
	Security Security `json:"security"`
	Password string   `json:"password"`
	Hidden   bool     `json:"hidden"`
}

// Parse reads a Wi-Fi code: WIFI:, then fields of a letter, a colon and a value, each ended by a
// semicolon, and one more semicolon at the end. A value escapes each of \ ; , : and " with a
// backslash. T is the security, S the name, P the password and H whether it is hidden; a field it
// does not know is passed over, as the format allows. The network is checked as Check does.
func Parse(code string) (Network, error) {
	if !strings.HasPrefix(code, Prefix) {
		return Network{}, errors.New("a Wi-Fi code begins WIFI:")
	}
	rest := code[len(Prefix):]
	var n Network
	seen := map[byte]bool{}
	for {
		if rest == ";" {
			break
		}
		if rest == "" {
			return Network{}, errors.New("a Wi-Fi code ends with two semicolons")
		}
		if len(rest) < 2 || rest[1] != ':' {
			return Network{}, errors.New("a Wi-Fi code's field is a letter and a colon")
		}
		name := rest[0]
		value, after, err := field(rest[2:])
		if err != nil {
			return Network{}, err
		}
		if seen[name] {
			return Network{}, fmt.Errorf("a Wi-Fi code gives %c twice", name)
		}
		seen[name] = true
		switch name {
		case 'T':
			n.Security = Security(value)
		case 'S':
			n.SSID = value
		case 'P':
			n.Password = value
		case 'H':
			n.Hidden = value == "true"
		}
		rest = after
	}
	if n.Security == "" {
		n.Security = Open
	}
	return n, n.Check()
}

// field reads one value up to the semicolon that ends it, undoing its escapes, and answers what follows.
func field(text string) (value, rest string, err error) {
	var b strings.Builder
	for i := 0; i < len(text); i++ {
		switch c := text[i]; c {
		case '\\':
			if i+1 == len(text) {
				return "", "", errors.New("a Wi-Fi code ends inside an escape")
			}
			i++
			b.WriteByte(text[i])
		case ';':
			return b.String(), text[i+1:], nil
		default:
			b.WriteByte(c)
		}
	}
	return "", "", errors.New("a Wi-Fi code's field has no semicolon after it")
}

// Check says what is wrong with a network, or nil: a name of 1 to 32 bytes, a security the reader
// knows, and a password of the form that security takes. WPA and SAE take a passphrase of 8 to 63
// characters a keyboard types, or 64 hex digits for WPA. WEP takes 5 or 13 characters, or 10 or 26 hex
// digits. An open network takes none. No value holds a control character.
func (n Network) Check() error {
	if n.SSID == "" || len(n.SSID) > 32 {
		return errors.New("a Wi-Fi network's name is 1 to 32 bytes")
	}
	if !utf8.ValidString(n.SSID) || hasControl(n.SSID) || hasControl(n.Password) {
		return errors.New("a Wi-Fi network's name and password hold no control character")
	}
	switch n.Security {
	case WPA, SAE:
		if hexDigits(n.Password) && len(n.Password) == 64 && n.Security == WPA {
			return nil
		}
		if len(n.Password) < 8 || len(n.Password) > 63 || !printable(n.Password) {
			return errors.New("a WPA password is 8 to 63 characters")
		}
	case WEP:
		if !(len(n.Password) == 5 || len(n.Password) == 13 || hexDigits(n.Password) && (len(n.Password) == 10 || len(n.Password) == 26)) || !printable(n.Password) {
			return errors.New("a WEP password is 5 or 13 characters, or 10 or 26 hex digits")
		}
	case Open:
		if n.Password != "" {
			return errors.New("an open Wi-Fi network takes no password")
		}
	default:
		return errors.New("a Wi-Fi network's security is WPA, SAE, WEP or none")
	}
	return nil
}

// hasControl says whether a text holds a control character.
func hasControl(text string) bool {
	return strings.IndexFunc(text, unicode.IsControl) >= 0
}

// printable says whether every character is one of the 95 a keyboard types, as a passphrase is.
func printable(text string) bool {
	for i := 0; i < len(text); i++ {
		if text[i] < 0x20 || text[i] > 0x7e {
			return false
		}
	}
	return true
}

// hexDigits says whether a text is hex digits alone.
func hexDigits(text string) bool {
	return text != "" && strings.Trim(text, "0123456789abcdefABCDEF") == ""
}

// Encode is the network as the Pending file holds it.
func (n Network) Encode() ([]byte, error) {
	if err := n.Check(); err != nil {
		return nil, err
	}
	return json.Marshal(n)
}

// Decode reads the Pending file, and checks the network it holds.
func Decode(text []byte) (Network, error) {
	var n Network
	decoder := json.NewDecoder(strings.NewReader(string(text)))
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&n); err != nil {
		return Network{}, fmt.Errorf("reading the Wi-Fi network: %w", err)
	}
	return n, n.Check()
}

// AddArguments are the arguments of nmcli that save the network as the reader's profile, joined
// whenever it is in range. iface names the Wi-Fi interface, and is empty for any. nmcli is run with
// them directly, never through a shell, so nothing in a name or a password is read as a command.
func (n Network) AddArguments(iface string) []string {
	arguments := []string{"connection", "add", "type", "wifi", "con-name", Profile}
	if iface != "" {
		arguments = append(arguments, "ifname", iface)
	}
	arguments = append(arguments, "ssid", n.SSID, "connection.autoconnect", "yes")
	if n.Hidden {
		arguments = append(arguments, "wifi.hidden", "yes")
	}
	switch n.Security {
	case WPA:
		arguments = append(arguments, "wifi-sec.key-mgmt", "wpa-psk", "wifi-sec.psk", n.Password)
	case SAE:
		arguments = append(arguments, "wifi-sec.key-mgmt", "sae", "wifi-sec.psk", n.Password)
	case WEP:
		arguments = append(arguments, "wifi-sec.key-mgmt", "none", "wifi-sec.wep-key-type", "key", "wifi-sec.wep-key0", n.Password)
	}
	return arguments
}
