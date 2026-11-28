package agent

import (
	"context"
	"crypto/rand"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"
)

type hostIdentity struct {
	Hub, Server, Key string
	Name             string `json:",omitempty"`
}

func identityPath(c Config) string { return filepath.Join(c.State, "credentials", "identity.json") }

// Only server-scoped credentials are persisted. Cloud passwords/sessions are never used here.
func LoadIdentity(c *Config) error {
	if c.Mode != "public" || c.Key != "" {
		return nil
	}
	file := identityPath(*c)
	info, e := os.Lstat(file)
	if os.IsNotExist(e) {
		return nil
	}
	if e != nil {
		return e
	}
	if !info.Mode().IsRegular() || info.Size() > 4096 {
		return errors.New("server identity must be a regular file")
	}
	data, e := os.ReadFile(file)
	if e != nil {
		return e
	}
	var saved hostIdentity
	if json.Unmarshal(data, &saved) != nil || (c.ID != "" && saved.Server != c.ID) || strings.TrimRight(saved.Hub, "/") != strings.TrimRight(c.Hub, "/") || len(saved.Key) != 64 || saved.Server == "" {
		return errors.New("stored server identity does not match this hub and server ID; use a separate --state directory")
	}
	if _, e = hex.DecodeString(saved.Key); e != nil {
		return errors.New("invalid stored server credential")
	}
	c.ID, c.Key = saved.Server, saved.Key
	if c.Name == "" {
		c.Name = saved.Name
	}
	return nil
}
func saveIdentity(c Config, pairedName string) error {
	file := identityPath(c)
	if e := os.MkdirAll(filepath.Dir(file), 0700); e != nil {
		return e
	}
	if e := os.Chmod(filepath.Dir(file), 0700); e != nil {
		return e
	}
	nonce := make([]byte, 8)
	if _, e := rand.Read(nonce); e != nil {
		return e
	}
	temporary := file + ".tmp-" + hex.EncodeToString(nonce)
	out, e := os.OpenFile(temporary, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0600)
	if e != nil {
		return e
	}
	defer os.Remove(temporary)
	e = json.NewEncoder(out).Encode(hostIdentity{Hub: c.Hub, Server: c.ID, Key: c.Key, Name: pairedName})
	if e == nil {
		e = out.Sync()
	}
	closeErr := out.Close()
	if e != nil {
		return e
	}
	if closeErr != nil {
		return closeErr
	}
	return os.Rename(temporary, file)
}
func Pair(ctx context.Context, c *Config, pin string, output io.Writer) error {
	if c.Mode != "public" {
		return errors.New("--pair requires --mode public")
	}
	if e := validateHub(c.Hub); e != nil {
		return e
	}
	pin = strings.ToUpper(strings.TrimSpace(pin))
	if len(pin) != 10 {
		return errors.New("setup PIN must be ten hexadecimal characters")
	}
	if _, e := hex.DecodeString(pin); e != nil {
		return errors.New("setup PIN must be ten hexadecimal characters")
	}
	a := Agent{cfg: Config{Hub: c.Hub}, client: hubClient()}
	var response struct {
		Server, Key, Name string
		ExpiresAt         string `json:"expires_at"`
	}
	if e := a.request(ctx, "POST", "/api/server-auth/pair", map[string]string{"pin": pin, "server": c.ID}, &response); e != nil {
		return fmt.Errorf("pair dedicated server: %w", e)
	}
	if response.Server == "" || len(response.Server) > 64 || (c.ID != "" && c.ID != response.Server) || len(response.Key) != 64 {
		return errors.New("invalid server identity returned")
	}
	for _, ch := range response.Server {
		if !((ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z') || (ch >= '0' && ch <= '9') || ch == '-' || ch == '_') {
			return errors.New("invalid server ID returned")
		}
	}
	if _, e := hex.DecodeString(response.Key); e != nil {
		return errors.New("invalid server token returned")
	}
	expires, e := time.Parse(time.RFC3339, response.ExpiresAt)
	if e != nil {
		return errors.New("invalid server token expiry returned")
	}
	paired := *c
	paired.ID, paired.Key = response.Server, response.Key
	if paired.Name == "" {
		paired.Name = response.Name
	}
	if e := saveIdentity(paired, paired.Name); e != nil {
		return fmt.Errorf("save credential for %s: %w; generate a re-pairing PIN for this ID", paired.ID, e)
	}
	*c = paired
	fmt.Fprintf(output, "Server ID: %s\nCredential expires: %s\n", paired.ID, expires.UTC().Format(time.RFC3339))
	return nil
}

func Authorize(ctx context.Context, c *Config, output io.Writer) error {
	if c.Mode != "public" {
		return errors.New("--login is only required for public servers")
	}
	if c.Key == "" {
		key := make([]byte, 32)
		if _, e := rand.Read(key); e != nil {
			return e
		}
		c.Key = hex.EncodeToString(key)
	}
	a, e := New(*c)
	if e != nil {
		return e
	}
	// Keep the host key before approval so interruption cannot orphan a registered server.
	if e = saveIdentity(*c, ""); e != nil {
		return fmt.Errorf("save private server credential: %w", e)
	}
	var start struct {
		Device string `json:"device"`
		Code   string `json:"user_code"`
	}
	if e = a.request(ctx, "POST", "/api/server-auth/start", map[string]string{"server": c.ID, "name": c.Name, "key": c.Key}, &start); e != nil {
		return fmt.Errorf("start server sign-in: %w", e)
	}
	if len(start.Device) != 64 || len(start.Code) != 12 {
		return errors.New("invalid server sign-in response")
	}
	if _, e = hex.DecodeString(start.Device); e != nil {
		return errors.New("invalid device secret")
	}
	if _, e = hex.DecodeString(start.Code); e != nil {
		return errors.New("invalid sign-in code")
	}
	link := strings.TrimRight(c.Hub, "/") + "/server-auth?code=" + url.QueryEscape(start.Code)
	fmt.Fprintf(output, "Open this URL in your browser and sign in as the server owner:\n%s\nCode: %s\nWaiting for explicit approval (five minutes).\n", link, start.Code)
	consumed := false
	defer func() {
		if !consumed {
			cancelCtx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
			defer cancel()
			a.request(cancelCtx, "POST", "/api/server-auth/cancel", map[string]string{"device": start.Device}, nil)
		}
	}()
	timeout := time.NewTimer(5 * time.Minute)
	defer timeout.Stop()
	tick := time.NewTicker(2 * time.Second)
	defer tick.Stop()
	for {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-timeout.C:
			return errors.New("server sign-in expired; retry --login")
		case <-tick.C:
			var result struct{ State, Server, Owner string }
			if e = a.request(ctx, "POST", "/api/server-auth/poll", map[string]string{"device": start.Device}, &result); e != nil {
				var status *hubStatusError
				if errors.As(e, &status) && status.Code == 429 {
					continue
				}
				return fmt.Errorf("server sign-in failed: %w", e)
			}
			if result.State == "pending" {
				continue
			}
			if result.State != "approved" || result.Server != c.ID || len(result.Owner) != 64 {
				return errors.New("invalid server ownership approval")
			}
			if _, e = hex.DecodeString(result.Owner); e != nil {
				return errors.New("invalid owner identity")
			}
			consumed = true
			fmt.Fprintln(output, "Server ownership confirmed. The owner can manage administrators under My servers.")
			return nil
		}
	}
}
func (a *Agent) Roles(w http.ResponseWriter, r *http.Request) {
	if r.Method != "POST" {
		http.Error(w, "POST required", 405)
		return
	}
	var in struct{ Secret string }
	if json.NewDecoder(http.MaxBytesReader(w, r.Body, 1024)).Decode(&in) != nil || subtle.ConstantTimeCompare([]byte(in.Secret), []byte(a.secret)) != 1 {
		http.Error(w, "denied", 401)
		return
	}
	var roles struct {
		Owner              string
		Admins, Moderators []string
		Bans               []struct {
			Account, Reason string
			Expires         int64
		}
		Commands []struct {
			ID                    json.Number
			Actor, Target, Reason string
		}
		Config struct {
			Revision int64
			Settings struct {
				Rotation          []string
				Bots              []int
				Difficulty, Speed int
				Voting            bool
			}
		}
		Maintenance struct {
			At             json.Number
			Action, Reason string
		}
		Winner      string
		WinnerRound string `json:"winner_round"`
	}
	if e := a.request(r.Context(), "GET", "/api/server/control", nil, &roles); e != nil {
		a.lastRoleSuccess.Store(0)
		http.Error(w, "server roles unavailable", 503)
		return
	}
	if !validAccount(roles.Owner) || len(roles.Admins) > 32 || len(roles.Moderators) > 32 || len(roles.Bans) > 128 || len(roles.Commands) > 32 {
		http.Error(w, "invalid roles", 502)
		return
	}
	for _, id := range append(append([]string{}, roles.Admins...), roles.Moderators...) {
		if !validAccount(id) {
			http.Error(w, "invalid role", 502)
			return
		}
	}
	for _, ban := range roles.Bans {
		if !validAccount(ban.Account) || len(ban.Reason) > 160 {
			http.Error(w, "invalid ban", 502)
			return
		}
	}
	for _, cmd := range roles.Commands {
		if _, err := cmd.ID.Int64(); err != nil || !validAccount(cmd.Actor) || !validAccount(cmd.Target) || len(cmd.Reason) > 160 {
			http.Error(w, "invalid command", 502)
			return
		}
	}
	a.lastRoleSuccess.Store(time.Now().Unix())
	if roles.Maintenance.At != "" {
		at, e := roles.Maintenance.At.Int64()
		if e != nil || at < 0 || len(roles.Maintenance.Reason) > 160 || (roles.Maintenance.Action != "stop" && roles.Maintenance.Action != "restart") {
			http.Error(w, "invalid maintenance", 502)
			return
		}
	}
	w.Header().Set("Content-Type", "text/plain")
	fmt.Fprintln(w, roles.Owner)
	if at, _ := roles.Maintenance.At.Int64(); at > 0 {
		fmt.Fprintf(w, "s:%d:%s:%s\n", at, roles.Maintenance.Action, hex.EncodeToString([]byte(roles.Maintenance.Reason)))
	}
	for _, id := range roles.Admins {
		fmt.Fprintln(w, id)
	}
	for _, id := range roles.Moderators {
		fmt.Fprintln(w, "m:"+id)
	}
	for _, ban := range roles.Bans {
		fmt.Fprintf(w, "b:%s:%d:%s\n", ban.Account, ban.Expires, hex.EncodeToString([]byte(ban.Reason)))
	}
	for _, cmd := range roles.Commands {
		fmt.Fprintf(w, "k:%s:%s:%s:%s\n", cmd.ID.String(), cmd.Actor, cmd.Target, hex.EncodeToString([]byte(cmd.Reason)))
	}
	if roles.Config.Revision > 0 {
		voting := 0
		if roles.Config.Settings.Voting {
			voting = 1
		}
		fmt.Fprintf(w, "c:%d:%d:%d:%d\n", roles.Config.Revision, roles.Config.Settings.Difficulty, roles.Config.Settings.Speed, voting)
		for _, path := range roles.Config.Settings.Rotation {
			fmt.Fprintln(w, "r:"+hex.EncodeToString([]byte(path)))
		}
		for _, team := range roles.Config.Settings.Bots {
			fmt.Fprintf(w, "t:%d\n", team)
		}
	}
	if roles.Winner != "" {
		fmt.Fprintf(w, "w:%s:%s\n", hex.EncodeToString([]byte(roles.WinnerRound)), hex.EncodeToString([]byte(roles.Winner)))
	}
}
