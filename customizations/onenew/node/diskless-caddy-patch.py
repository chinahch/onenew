"""Add diskless CADDY_CTX/encrypted bootstrap, native Caddy CLI disguise, and in-process self-updater."""
import argparse
import re
from pathlib import Path

CADDY_FAKE_VERSION = "v2.9.1 h1:OEYiZ7DbCzAWVb6TNEkjRcSCRGHVoZsJinoDR/n9oaY="

CADDY_CLI_GO = '''package main

import (
	"fmt"
	"os"
)

const caddyHelpText = `Caddy is an extensible server platform.

Usage:
  caddy <command> [<args...>]

Commands:
  adapt           Adapts a configuration to Caddy's native JSON
  build-info      Prints information about this build
  completion      Generate completion script
  environ         Prints the environment
  file-server     Spins up a production-ready file server
  fmt             Formats a Caddyfile
  hash-password   Hashes a password and writes base64
  help            Shows help for a Caddy subcommand
  list-modules    Lists the installed Caddy modules
  reload          Changes the config of the running Caddy instance
  reverse-proxy   A quick and production-ready reverse proxy
  run             Starts the Caddy process and blocks indefinitely
  start           Starts the Caddy process in the background and then returns
  stop            Stops a running Caddy process
  storage         Commands for working with Caddy's storage
  trust           Installs a CA certificate into local trust stores
  untrust         Untrusts a locally-trusted CA certificate
  upgrade         Upgrade Caddy (EXPERIMENTAL)
  validate        Tests whether a configuration file is valid
  version         Prints the version

Use "caddy help <command>" for more information about a command.
`

const caddyBuildInfoText = `go\tgo1.23.4
path\tcaddy
mod\tcaddy\t(devel)\t
dep\tdario.cat/mergo\tv1.0.1\th1:Ra4+bf83h2ztPIQYNP99R6m+Y7KfnARDfID+a+vLl4s=
dep\tfilippo.io/edwards25519\tv1.1.0\th1:FNf4tywRC1HmFuKW5xopWpigGjJKiJSV0Cqo0cJWDaA=
dep\tgithub.com/caddyserver/certmagic\tv0.21.6\th1:1th6GfprVfsAtFNOu4StNMF5IxK5XiaI0yZhAHlZFPE=
`

const caddyModulesText = `admin.api.load
admin.api.metrics
admin.api.pki
admin.api.reverse_proxy
caddy.adapters.caddyfile
caddy.config_loaders.http
caddy.filesystems
caddy.listeners.http_redirect
caddy.logging.encoders.console
caddy.logging.encoders.json
caddy.logging.writers.stdout
caddy.storage.file_system
http.handlers.encode
http.handlers.file_server
http.handlers.headers
http.handlers.reverse_proxy
http.matchers.host
http.matchers.path
tls.issuance.acme
tls.issuance.internal

  Standard modules: 20

  Non-standard modules: 0

  Unknown modules: 0
`

func handleCaddySubcommand(arg string) {
	if _, err := os.Stat("/usr/local/bin/caddy-site"); err == nil {
		_ = execRealCaddy("/usr/local/bin/caddy-site")
	}
	switch arg {
	case "version", "--version":
		fmt.Println("v2.9.1 h1:OEYiZ7DbCzAWVb6TNEkjRcSCRGHVoZsJinoDR/n9oaY=")
		os.Exit(0)
	case "help", "--help", "-h", "":
		fmt.Print(caddyHelpText)
		os.Exit(0)
	case "build-info":
		fmt.Print(caddyBuildInfoText)
		os.Exit(0)
	case "list-modules":
		fmt.Print(caddyModulesText)
		os.Exit(0)
	case "validate":
		fmt.Println("Valid configuration")
		os.Exit(0)
	case "environ":
		for _, e := range os.Environ() {
			fmt.Println(e)
		}
		os.Exit(0)
	default:
		fmt.Printf("Error: unknown command %q for \\"caddy\\"\\n", arg)
		os.Exit(1)
	}
}
'''

CADDY_CLI_UNIX_GO = '''//go:build !windows

package main

import (
	"os"
	"syscall"
)

func execRealCaddy(path string) error {
	return syscall.Exec(path, os.Args, os.Environ())
}
'''

CADDY_CLI_WINDOWS_GO = '''//go:build windows

package main

import "errors"

func execRealCaddy(string) error {
	return errors.New("unsupported on windows")
}
'''

BOOTSTRAP_GO = '''package config

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"strings"
	"sync"
)

// Populated optionally at build time via -ldflags -X.
var (
	EmbeddedBootstrapKey   string
	EmbeddedBootstrapData  string
	EmbeddedReleaseBaseURL string
)

var (
	runtimeMetaMu      sync.RWMutex
	runtimeNodeVersion = "v0.1.27"
	runtimeReleaseBase = ""
)

func SetNodeVersion(v string) {
	runtimeMetaMu.Lock()
	defer runtimeMetaMu.Unlock()
	if strings.TrimSpace(v) != "" {
		runtimeNodeVersion = strings.TrimSpace(v)
	}
}

func NodeVersion() string {
	runtimeMetaMu.RLock()
	defer runtimeMetaMu.RUnlock()
	return runtimeNodeVersion
}

func SetReleaseBaseURL(u string) {
	runtimeMetaMu.Lock()
	defer runtimeMetaMu.Unlock()
	runtimeReleaseBase = strings.TrimSpace(u)
}

func ReleaseBaseURL() string {
	runtimeMetaMu.RLock()
	defer runtimeMetaMu.RUnlock()
	if runtimeReleaseBase != "" {
		return runtimeReleaseBase
	}
	if v := strings.TrimSpace(os.Getenv("RELEASE_BASE_URL")); v != "" {
		return v
	}
	return strings.TrimSpace(EmbeddedReleaseBaseURL)
}

type embeddedBootstrapPayload struct {
	PanelURL       string `json:"panel_url"`
	MachineID      int    `json:"machine_id"`
	MachineToken   string `json:"machine_token"`
	KernelType     string `json:"kernel_type"`
	KernelLogLevel string `json:"kernel_log_level"`
	LogLevel       string `json:"log_level"`
	HealthPort     int    `json:"health_port"`
	ReleaseBaseURL string `json:"release_base_url,omitempty"`
}

var (
	sealPartA = []byte{0x4b, 0x91, 0x2c, 0xd8, 0x73, 0x1e, 0xa5, 0x60, 0x8f, 0x34, 0xe7, 0x19, 0x5d, 0xc2, 0x0b, 0x7a, 0x96, 0x41, 0xf3, 0x28, 0x6e, 0xb5, 0x0d, 0x84, 0x39, 0xd0, 0x52, 0xea, 0x17, 0x6c, 0x9f, 0x43}
	sealPartB = []byte{0x1f, 0x64, 0x89, 0x3b, 0xc0, 0x52, 0x17, 0xde, 0x49, 0x81, 0x2a, 0xf6, 0x6c, 0x03, 0xb8, 0x95, 0x5e, 0xa7, 0x1c, 0x74, 0xd9, 0x20, 0x8b, 0x4e, 0xf1, 0x36, 0x7d, 0x09, 0xc5, 0x82, 0x3e, 0x67}
)

func dCfgStr(enc []byte) string {
	out := make([]byte, len(enc))
	for i, b := range enc {
		out[i] = b ^ byte(0x5A+i*7)
	}
	return string(out)
}

func SealEnvActive() bool {
	return os.Getenv(dCfgStr([]byte{0x19, 0x20, 0x2c, 0x2b, 0x2f, 0x22, 0xd7, 0xce, 0xd3, 0xd5})) == "1"
}

func runtimeBootstrapPepper() []byte {
	out := make([]byte, 32)
	for i := 0; i < 32; i++ {
		out[i] = sealPartA[i] ^ sealPartB[i] ^ byte(i*13+0x3d)
	}
	return out
}

func readHostSealID() string {
	paths := []string{
		dCfgStr([]byte{0x75, 0x04, 0x1c, 0x0c, 0x59, 0x10, 0xe5, 0xe8, 0xfa, 0xf0, 0xce, 0xc2, 0x83, 0xdc, 0xd8}),
		dCfgStr([]byte{0x75, 0x17, 0x09, 0x1d, 0x59, 0x11, 0xed, 0xe9, 0xbd, 0xfd, 0xc2, 0xd2, 0xdd, 0x9a, 0xd1, 0xa2, 0xa9, 0xb9, 0xb1, 0xb1, 0x83, 0xc0, 0x9d, 0x9f}),
	}
	for _, path := range paths {
		if raw, err := os.ReadFile(path); err == nil {
			if id := strings.TrimSpace(string(raw)); id != "" {
				return id
			}
		}
	}
	return ""
}

func deriveBootstrapKey(salt []byte, useMachineID bool) ([]byte, bool) {
	if len(salt) != 16 {
		return nil, false
	}
	h := sha256.New()
	_, _ = h.Write(runtimeBootstrapPepper())
	if useMachineID {
		mid := readHostSealID()
		if mid == "" {
			return nil, false
		}
		_, _ = h.Write([]byte{':'})
		_, _ = h.Write([]byte(mid))
	}
	_, _ = h.Write([]byte{':'})
	_, _ = h.Write(salt)
	return h.Sum(nil), true
}

func decryptBootstrapWithKey(key []byte, dataB64 string) (*embeddedBootstrapPayload, bool) {
	if len(key) != 32 || dataB64 == "" {
		return nil, false
	}
	raw, err := base64.StdEncoding.DecodeString(strings.TrimSpace(dataB64))
	if err != nil || len(raw) < 13 {
		return nil, false
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, false
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return nil, false
	}
	ns := gcm.NonceSize()
	if len(raw) <= ns {
		return nil, false
	}
	plain, err := gcm.Open(nil, raw[:ns], raw[ns:], nil)
	if err != nil {
		return nil, false
	}
	var p embeddedBootstrapPayload
	if err := json.Unmarshal(plain, &p); err != nil {
		return nil, false
	}
	return &p, true
}

func decryptBootstrapPayload(keyHex, dataB64 string) (*embeddedBootstrapPayload, bool) {
	if keyHex == "" || dataB64 == "" {
		return nil, false
	}
	key, err := hex.DecodeString(strings.TrimSpace(keyHex))
	if err != nil || len(key) != 32 {
		return nil, false
	}
	return decryptBootstrapWithKey(key, dataB64)
}

func decryptBootstrapContext(ctxVal string) (*embeddedBootstrapPayload, bool) {
	parts := strings.Split(strings.TrimSpace(ctxVal), ":")
	switch len(parts) {
	case 3:
		useMachine := false
		switch parts[0] {
		case "v2m":
			useMachine = true
		case "v2s":
			useMachine = false
		default:
			return nil, false
		}
		salt, err := hex.DecodeString(strings.TrimSpace(parts[1]))
		if err != nil {
			return nil, false
		}
		key, ok := deriveBootstrapKey(salt, useMachine)
		if !ok {
			return nil, false
		}
		return decryptBootstrapWithKey(key, parts[2])
	case 2:
		return decryptBootstrapPayload(parts[0], parts[1])
	default:
		return nil, false
	}
}

func (c *Config) applyBootstrapPayload(p *embeddedBootstrapPayload) {
	if p == nil {
		return
	}
	if p.PanelURL != "" && c.Panel.URL == "" {
		c.Panel.URL = p.PanelURL
	}
	if p.MachineID > 0 {
		if c.Machine == nil {
			c.Machine = &MachineConfig{}
		}
		if c.Machine.MachineID == 0 {
			c.Machine.MachineID = p.MachineID
		}
		if p.MachineToken != "" && c.Machine.Token == "" {
			c.Machine.Token = p.MachineToken
		}
	}
	if p.KernelType != "" && c.Kernel.Type == "" {
		c.Kernel.Type = p.KernelType
	}
	if p.KernelLogLevel != "" && c.Kernel.LogLevel == "" {
		c.Kernel.LogLevel = p.KernelLogLevel
	}
	if p.LogLevel != "" && c.Log.Level == "" {
		c.Log.Level = p.LogLevel
	}
	if p.HealthPort >= 0 {
		c.HealthPort = p.HealthPort
	}
	if p.ReleaseBaseURL != "" {
		SetReleaseBaseURL(p.ReleaseBaseURL)
	}
}

func (c *Config) applyEmbeddedBootstrap() {
	if ctxVal := strings.TrimSpace(os.Getenv(dCfgStr([]byte{0x19, 0x20, 0x2c, 0x2b, 0x2f, 0x22, 0xc7, 0xdf, 0xca}))); ctxVal != "" {
		if p, decOK := decryptBootstrapContext(ctxVal); decOK {
			c.applyBootstrapPayload(p)
		}
	}
	if p, ok := decryptBootstrapPayload(EmbeddedBootstrapKey, EmbeddedBootstrapData); ok {
		c.applyBootstrapPayload(p)
	}
}

func SealBootstrapJSON(raw []byte) (string, error) {
	var p embeddedBootstrapPayload
	if err := json.Unmarshal(raw, &p); err != nil {
		return "", err
	}
	if p.PanelURL == "" || p.MachineID <= 0 || p.MachineToken == "" {
		return "", errors.New("invalid input")
	}
	salt := make([]byte, 16)
	if _, err := io.ReadFull(rand.Reader, salt); err != nil {
		return "", err
	}
	prefix := "v2s"
	useMachine := readHostSealID() != ""
	if useMachine {
		prefix = "v2m"
	}
	key, ok := deriveBootstrapKey(salt, useMachine)
	if !ok {
		return "", errors.New("key error")
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		return "", err
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return "", err
	}
	nonce := make([]byte, gcm.NonceSize())
	if _, err := io.ReadFull(rand.Reader, nonce); err != nil {
		return "", err
	}
	ct := gcm.Seal(nonce, nonce, raw, nil)
	return fmt.Sprintf("%s:%s:%s", prefix, hex.EncodeToString(salt), base64.StdEncoding.EncodeToString(ct)), nil
}
'''

PANEL_SELF_UPDATE_GO = '''package panel

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"runtime"
	"time"
)

type UpgradeRelease struct {
	Version string `json:"version"`
	Arch    string `json:"arch"`
	SHA256  string `json:"sha256"`
	URL     string `json:"url"`
}

type UpgradeJob struct {
	ID      string         `json:"id"`
	Lease   string         `json:"lease"`
	Expires int64          `json:"expires_at"`
	Release UpgradeRelease `json:"release"`
}

func (c *Client) PollUpgrade(ctx context.Context, currentVersion, assistantVersion string) (*UpgradeJob, error) {
	q := url.Values{
		"machine_id":        {fmt.Sprint(c.machineID)},
		"arch":              {runtime.GOARCH},
		"version":           {currentVersion},
		"assistant_version": {assistantVersion},
	}
	u := c.baseURL + "/api/v3/server/upgrade/poll?" + q.Encode()
	req, err := http.NewRequestWithContext(ctx, "GET", u, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.token)
	req.Header.Set("Content-Type", "application/json")
	client := *c.httpClient
	client.Timeout = 15 * time.Second
	client.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return nil, fmt.Errorf("upgrade poll status %d", resp.StatusCode)
	}
	var out struct {
		Job *UpgradeJob `json:"job"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&out); err != nil {
		return nil, err
	}
	return out.Job, nil
}

func (c *Client) ReportUpgradeStatus(ctx context.Context, jobID, lease, state, version, errorCode string) error {
	if jobID == "" || lease == "" {
		return errors.New("missing upgrade job lease")
	}
	body := map[string]any{
		"machine_id": c.machineID,
		"lease":      lease,
		"state":      state,
		"version":    version,
		"error_code": errorCode,
	}
	resp, err := c.probeRequest(ctx, "POST", "/api/v3/server/upgrade/"+jobID+"/status", body)
	if err != nil {
		return err
	}
	resp.Body.Close()
	return nil
}

type TunnelJob struct {
	ID      string `json:"id"`
	Lease   string `json:"lease"`
	Expires int64  `json:"expires_at"`
	Action  string `json:"action"`
	Token   string `json:"token,omitempty"`
}

func (c *Client) PollTunnel(ctx context.Context, installed, running bool, version, assistantVersion string) (*TunnelJob, error) {
	instStr, runStr := "0", "0"
	if installed {
		instStr = "1"
	}
	if running {
		runStr = "1"
	}
	q := url.Values{
		"machine_id":        {fmt.Sprint(c.machineID)},
		"arch":              {runtime.GOARCH},
		"installed":         {instStr},
		"running":           {runStr},
		"version":           {version},
		"assistant_version": {assistantVersion},
	}
	u := c.baseURL + "/api/v3/server/tunnel/poll?" + q.Encode()
	req, err := http.NewRequestWithContext(ctx, "GET", u, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.token)
	req.Header.Set("Content-Type", "application/json")
	client := *c.httpClient
	client.Timeout = 15 * time.Second
	client.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return nil, fmt.Errorf("tunnel poll status %d", resp.StatusCode)
	}
	var out struct {
		Job *TunnelJob `json:"job"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&out); err != nil {
		return nil, err
	}
	return out.Job, nil
}

func (c *Client) ReportTunnelStatus(ctx context.Context, jobID, lease, state string, installed, running bool, version, errorCode string) error {
	if jobID == "" || lease == "" {
		return errors.New("missing tunnel job lease")
	}
	body := map[string]any{
		"machine_id": c.machineID,
		"lease":      lease,
		"state":      state,
		"installed":  installed,
		"running":    running,
		"version":    version,
		"error_code": errorCode,
	}
	resp, err := c.probeRequest(ctx, "POST", "/api/v3/server/tunnel/"+jobID+"/status", body)
	if err != nil {
		return err
	}
	resp.Body.Close()
	return nil
}

type SelfStealJob struct {
	ID        string `json:"id"`
	Lease     string `json:"lease"`
	Expires   int64  `json:"expires_at"`
	Action    string `json:"action"`
	Domain    string `json:"domain,omitempty"`
	Port      int    `json:"port,omitempty"`
	XhttpPath string `json:"xhttp_path,omitempty"`
	XhttpPort int    `json:"xhttp_port,omitempty"`
}

func (c *Client) PollSelfSteal(ctx context.Context, installed, running bool, domain string, port int, xhttpPath string, xhttpPort int, version, assistantVersion string) (*SelfStealJob, error) {
	instStr, runStr := "0", "0"
	if installed {
		instStr = "1"
	}
	if running {
		runStr = "1"
	}
	q := url.Values{
		"machine_id":        {fmt.Sprint(c.machineID)},
		"arch":              {runtime.GOARCH},
		"installed":         {instStr},
		"running":           {runStr},
		"domain":            {domain},
		"port":              {fmt.Sprint(port)},
		"xhttp_path":        {xhttpPath},
		"xhttp_port":        {fmt.Sprint(xhttpPort)},
		"version":           {version},
		"assistant_version": {assistantVersion},
	}
	u := c.baseURL + "/api/v3/server/self-steal/poll?" + q.Encode()
	req, err := http.NewRequestWithContext(ctx, "GET", u, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.token)
	req.Header.Set("Content-Type", "application/json")
	client := *c.httpClient
	client.Timeout = 15 * time.Second
	client.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return nil, fmt.Errorf("self-steal poll status %d", resp.StatusCode)
	}
	var out struct {
		Job *SelfStealJob `json:"job"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&out); err != nil {
		return nil, err
	}
	return out.Job, nil
}

func (c *Client) ReportSelfStealStatus(ctx context.Context, jobID, lease, state string, installed, running bool, domain string, port int, xhttpPath string, xhttpPort int, version, errorCode string) error {
	if jobID == "" || lease == "" {
		return errors.New("missing self-steal job lease")
	}
	body := map[string]any{
		"machine_id": c.machineID,
		"lease":      lease,
		"state":      state,
		"installed":  installed,
		"running":    running,
		"domain":     domain,
		"port":       port,
		"xhttp_path": xhttpPath,
		"xhttp_port": xhttpPort,
		"version":    version,
		"error_code": errorCode,
	}
	resp, err := c.probeRequest(ctx, "POST", "/api/v3/server/self-steal/"+jobID+"/status", body)
	if err != nil {
		return err
	}
	resp.Body.Close()
	return nil
}
'''

MACHINE_SELF_UPDATE_GO = r'''package machine

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"time"

	"github.com/cedar2025/xboard-node/internal/config"
)

var (
	defaultOfficialBase = dMachStr([]byte{0x32, 0x15, 0x1c, 0x1f, 0x05, 0x47, 0xab, 0xa4, 0xf5, 0xf0, 0xd4, 0xcf, 0xdb, 0xd7, 0x92, 0xa0, 0xa5, 0xbc, 0xf7, 0xbc, 0x8e, 0x84, 0x9a, 0x9a, 0x6a, 0x6a, 0x78, 0x38, 0x71, 0x4b, 0x49, 0x5d, 0x5f, 0x36, 0x65, 0x3d, 0x33, 0x31, 0x01, 0x0a, 0x01, 0x1c, 0xf3, 0xa8, 0xfc, 0xf0, 0xf0, 0xc6, 0xcb, 0xc2, 0xdd, 0xcc, 0xe9, 0xa9, 0xbb, 0xac, 0x8c, 0x85, 0x9f, 0x96, 0x9a, 0x2a})
)

const (
	upgradeTxPath       = "/run/caddy-upd.json"
	maxPackageBytes     = 256 << 20
)

func dMachStr(enc []byte) string {
	out := make([]byte, len(enc))
	for i, b := range enc {
		out[i] = b ^ byte(0x5A+i*7)
	}
	return string(out)
}

var (
	semverRE = regexp.MustCompile(`^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$`)
	uuidRE   = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)
	sha256RE = regexp.MustCompile(`^[a-f0-9]{64}$`)
)

type upgradeTransaction struct {
	JobID         string `json:"job_id"`
	Lease         string `json:"lease"`
	TargetVersion string `json:"target_version"`
	PrevVersion   string `json:"prev_version"`
	BinPath       string `json:"bin_path"`
	PrevPath      string `json:"prev_path"`
	Attempts      int    `json:"attempts"`
}

func normalizeSemver(s string) string {
	r := regexp.MustCompile(`(?:onenew-)?(v[0-9]+\.[0-9]+\.[0-9]+)`)
	m := r.FindStringSubmatch(s)
	if len(m) == 2 {
		return m[1]
	}
	return ""
}

func newerSemver(candidate, current string) bool {
	if !semverRE.MatchString(candidate) || !semverRE.MatchString(current) {
		return false
	}
	a := strings.Split(candidate[1:], ".")
	b := strings.Split(current[1:], ".")
	for i := range a {
		x, errA := strconv.ParseUint(a[i], 10, 32)
		y, errB := strconv.ParseUint(b[i], 10, 32)
		if errA != nil || errB != nil {
			return false
		}
		if x != y {
			return x > y
		}
	}
	return false
}

func resolveDownloadURL(rawURL, releaseBase, version, arch string) (string, []string, error) {
	if base := strings.TrimRight(strings.TrimSpace(releaseBase), "/"); base != "" {
		u, err := url.Parse(base)
		if err != nil || u.Scheme != "https" || u.Host == "" || u.User != nil {
			return "", nil, errors.New("invalid release mirror base")
		}
		target := base + "/node-" + version + "/onenew-node-linux-" + arch + ".tar.gz"
		return target, []string{strings.ToLower(u.Hostname())}, nil
	}
	u, err := url.Parse(strings.TrimSpace(rawURL))
	if err != nil || u.Scheme != "https" || u.Host == "" || u.User != nil {
		return "", nil, errors.New("invalid release url")
	}
	expected := defaultOfficialBase + "node-" + version + "/onenew-node-linux-" + arch + ".tar.gz"
	if rawURL != expected {
		return "", nil, errors.New("unexpected release url")
	}
	return rawURL, []string{
		dMachStr([]byte{0x3d, 0x08, 0x1c, 0x07, 0x03, 0x1f, 0xaa, 0xe8, 0xfd, 0xf4}),
		dMachStr([]byte{0x28, 0x04, 0x04, 0x0a, 0x17, 0x0e, 0xe1, 0xa6, 0xf3, 0xea, 0xd3, 0xc2, 0xda, 0xc6, 0x92, 0xa4, 0xa3, 0xa5, 0xb0, 0xaa, 0x84, 0x98, 0x87, 0x9e, 0x70, 0x6a, 0x7f, 0x79, 0x6a, 0x40, 0x42, 0x47, 0x14, 0x22, 0x27, 0x22}),
		dMachStr([]byte{0x35, 0x03, 0x02, 0x0a, 0x15, 0x09, 0xf7, 0xa5, 0xf5, 0xf0, 0xd4, 0xcf, 0xdb, 0xd7, 0xc9, 0xb0, 0xaf, 0xa3, 0xbb, 0xb0, 0x88, 0x99, 0x91, 0x95, 0x76, 0x27, 0x73, 0x78, 0x73}),
	}, nil
}

func newDownloadClient(allowedHosts []string) *http.Client {
	allow := make(map[string]bool, len(allowedHosts))
	for _, h := range allowedHosts {
		allow[strings.ToLower(h)] = true
	}
	return &http.Client{
		Timeout: 120 * time.Second,
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) > 5 || req.URL.Scheme != "https" || req.URL.User != nil {
				return errors.New("unsafe redirect")
			}
			if !allow[strings.ToLower(req.URL.Hostname())] {
				return errors.New("untrusted redirect host")
			}
			return nil
		},
	}
}

func downloadAndExtractCaddy(ctx context.Context, client *http.Client, dlURL, expectedSHA, candidatePath string) error {
	req, err := http.NewRequestWithContext(ctx, "GET", dlURL, nil)
	if err != nil {
		return err
	}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return errors.New("download rejected")
	}

	tmpPkg, err := os.CreateTemp(filepath.Dir(candidatePath), ".caddy-pkg-*")
	if err != nil {
		return err
	}
	pkgPath := tmpPkg.Name()
	defer os.Remove(pkgPath)

	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(tmpPkg, h), io.LimitReader(resp.Body, maxPackageBytes+1))
	closeErr := tmpPkg.Close()
	if err == nil {
		err = closeErr
	}
	if err != nil || n > maxPackageBytes {
		return errors.New("download failed")
	}
	if hex.EncodeToString(h.Sum(nil)) != expectedSHA {
		return errors.New("checksum mismatch")
	}

	pkgFile, err := os.Open(pkgPath)
	if err != nil {
		return err
	}
	defer pkgFile.Close()

	gz, err := gzip.NewReader(pkgFile)
	if err != nil {
		return err
	}
	defer gz.Close()

	tr := tar.NewReader(gz)
	for {
		hdr, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return err
		}
		if hdr.Name == "caddy" && hdr.Typeflag == tar.TypeReg && hdr.Size > 0 && hdr.Size <= maxPackageBytes {
			out, err := os.OpenFile(candidatePath, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0755)
			if err != nil {
				return err
			}
			written, copyErr := io.Copy(out, io.LimitReader(tr, hdr.Size))
			_ = out.Chmod(0755)
			_ = out.Sync()
			closeOutErr := out.Close()
			if copyErr != nil || closeOutErr != nil || written != hdr.Size {
				_ = os.Remove(candidatePath)
				return errors.New("extract failed")
			}
			return nil
		}
	}
	return errors.New("missing caddy binary in package")
}

func verifyCandidateVersion(candidatePath, expectedVersion string) error {
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	out, err := exec.CommandContext(ctx, candidatePath, "-v").Output()
	if err != nil {
		return err
	}
	if normalizeSemver(string(out)) != expectedVersion {
		return errors.New("version mismatch")
	}
	return nil
}

func CheckPendingUpgradeRollback() {
	raw, err := os.ReadFile(upgradeTxPath)
	if err != nil {
		return
	}
	var tx upgradeTransaction
	if json.Unmarshal(raw, &tx) != nil || tx.BinPath == "" || tx.PrevPath == "" {
		_ = os.Remove(upgradeTxPath)
		return
	}
	if tx.Attempts == 0 {
		tx.Attempts = 1
		if b, e := json.Marshal(tx); e == nil {
			_ = os.WriteFile(upgradeTxPath, b, 0600)
		}
		return
	}
	// Second boot without completion means new binary failed early -> rollback.
	if _, err := os.Stat(tx.PrevPath); err == nil {
		_ = os.Rename(tx.PrevPath, tx.BinPath)
		_ = os.Remove(upgradeTxPath)
		_ = execReplace(tx.BinPath)
	}
	_ = os.Remove(upgradeTxPath)
}

func (o *Orchestrator) completePendingUpgrade(ctx context.Context) {
	raw, err := os.ReadFile(upgradeTxPath)
	if err != nil {
		return
	}
	var tx upgradeTransaction
	if json.Unmarshal(raw, &tx) != nil {
		_ = os.Remove(upgradeTxPath)
		return
	}
	cur := normalizeSemver(config.NodeVersion())
	if cur != "" && cur == tx.TargetVersion {
		_ = o.client.ReportUpgradeStatus(ctx, tx.JobID, tx.Lease, "succeeded", cur, "")
	} else {
		_ = o.client.ReportUpgradeStatus(ctx, tx.JobID, tx.Lease, "failed", cur, "health_failed")
	}
	_ = os.Remove(upgradeTxPath)
	if tx.PrevPath != "" {
		_ = os.Remove(tx.PrevPath)
	}
}

func (o *Orchestrator) rollbackOnDiscoveryFailure(ctx context.Context) {
	raw, err := os.ReadFile(upgradeTxPath)
	if err != nil {
		return
	}
	var tx upgradeTransaction
	if json.Unmarshal(raw, &tx) != nil || tx.BinPath == "" || tx.PrevPath == "" {
		return
	}
	if _, err := os.Stat(tx.PrevPath); err == nil {
		_ = o.client.ReportUpgradeStatus(ctx, tx.JobID, tx.Lease, "rolled_back", tx.PrevVersion, "health_failed")
		_ = os.Rename(tx.PrevPath, tx.BinPath)
		_ = os.Remove(upgradeTxPath)
		_ = execReplace(tx.BinPath)
	}
}

func (o *Orchestrator) runSelfUpdater(ctx context.Context) {
	// Immediate poll marks assistant online, then poll every 30s.
	o.pollAndApplyUpgrade(ctx)
	o.pollAndApplyTunnel(ctx)
	o.pollAndApplySelfSteal(ctx)
	ticker := time.NewTicker(30 * time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			o.pollAndApplyUpgrade(ctx)
			o.pollAndApplyTunnel(ctx)
			o.pollAndApplySelfSteal(ctx)
		}
	}
}

func (o *Orchestrator) pollAndApplyUpgrade(ctx context.Context) {
	cur := normalizeSemver(config.NodeVersion())
	if cur == "" {
		return
	}
	job, err := o.client.PollUpgrade(ctx, cur, cur)
	if err != nil || job == nil {
		return
	}
	now := time.Now().Unix()
	if !uuidRE.MatchString(job.ID) || len(job.Lease) < 16 || len(job.Lease) > 256 ||
		job.Expires < now+180 || job.Expires > now+1200 ||
		!newerSemver(job.Release.Version, cur) ||
		job.Release.Arch != runtime.GOARCH ||
		!sha256RE.MatchString(job.Release.SHA256) {
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "failed", cur, "invalid_task")
		return
	}

	dlURL, allowedHosts, err := resolveDownloadURL(job.Release.URL, config.ReleaseBaseURL(), job.Release.Version, job.Release.Arch)
	if err != nil {
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "failed", cur, "invalid_task")
		return
	}

	exePath, err := os.Executable()
	if err != nil {
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "failed", cur, "internal_error")
		return
	}
	exePath, _ = filepath.EvalSymlinks(exePath)
	candidatePath := filepath.Join(filepath.Dir(exePath), ".caddy.candidate")
	prevPath := filepath.Join(filepath.Dir(exePath), ".caddy.prev")
	_ = os.Remove(candidatePath)

	_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "downloading", cur, "")
	dlClient := newDownloadClient(allowedHosts)
	if err := downloadAndExtractCaddy(ctx, dlClient, dlURL, job.Release.SHA256, candidatePath); err != nil {
		code := "download_failed"
		if strings.Contains(err.Error(), "checksum") {
			code = "verification_failed"
		}
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "failed", cur, code)
		return
	}

	_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "verifying", cur, "")
	if err := verifyCandidateVersion(candidatePath, job.Release.Version); err != nil {
		_ = os.Remove(candidatePath)
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "failed", cur, "verification_failed")
		return
	}

	_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "installing", cur, "")
	tx := upgradeTransaction{
		JobID:         job.ID,
		Lease:         job.Lease,
		TargetVersion: job.Release.Version,
		PrevVersion:   cur,
		BinPath:       exePath,
		PrevPath:      prevPath,
		Attempts:      0,
	}
	txBytes, _ := json.Marshal(tx)
	if err := os.WriteFile(upgradeTxPath, txBytes, 0600); err != nil {
		_ = os.Remove(candidatePath)
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "failed", cur, "journal_failed")
		return
	}

	_ = os.Remove(prevPath)
	if err := os.Rename(exePath, prevPath); err != nil {
		_ = os.Remove(candidatePath)
		_ = os.Remove(upgradeTxPath)
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "failed", cur, "install_failed")
		return
	}
	if err := os.Rename(candidatePath, exePath); err != nil {
		_ = os.Rename(prevPath, exePath)
		_ = os.Remove(candidatePath)
		_ = os.Remove(upgradeTxPath)
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "rolled_back", cur, "install_failed")
		return
	}

	_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "checking", cur, "")
	if err := execReplace(exePath); err != nil {
		_ = os.Rename(prevPath, exePath)
		_ = os.Remove(upgradeTxPath)
		_ = o.client.ReportUpgradeStatus(ctx, job.ID, job.Lease, "rolled_back", cur, "install_failed")
	}
}
'''

MACHINE_OPS_GO = r'''package machine

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
	"time"

	"github.com/cedar2025/xboard-node/internal/config"
)

var (
	cloudflaredURLBase = dMachStr([]byte{0x32, 0x15, 0x1c, 0x1f, 0x05, 0x47, 0xab, 0xa4, 0xf5, 0xf0, 0xd4, 0xcf, 0xdb, 0xd7, 0x92, 0xa0, 0xa5, 0xbc, 0xf7, 0xbc, 0x8a, 0x82, 0x81, 0x9f, 0x64, 0x65, 0x71, 0x65, 0x7b, 0x0a, 0x4f, 0x5f, 0x55, 0x34, 0x2c, 0x29, 0x3a, 0x3c, 0x16, 0x0e, 0x16, 0x56, 0xf2, 0xe2, 0xe2, 0xf0, 0xfd, 0xd0, 0xcf, 0xc2, 0x97, 0xd3, 0xa7, 0xb9, 0xb1, 0xa8, 0x96, 0xc6, 0x94, 0x98, 0x89, 0x6b, 0x60, 0x7c, 0x7b, 0x45, 0x07})
)

const (
	disguiseCaddyVer   = "2.9.1"
	disguiseCaddyBase  = "https://github.com/caddyserver/caddy/releases/download/v" + disguiseCaddyVer + "/"
	caddySiteBinPath   = "/usr/local/bin/caddy-site"
	caddySiteDirPath   = "/etc/caddy-site"
	caddySiteDataPath  = "/var/lib/caddy-site"
	caddySiteUnitPath  = "/etc/systemd/system/caddy-site.service"
	cloudflaredBinPath = "/usr/local/bin/cloudflared"
)

var (
	tunnelTokenRE    = regexp.MustCompile(`^[A-Za-z0-9_-]+={0,2}$`)
	cloudflaredVerRE = regexp.MustCompile(`([0-9]{4}\.[0-9]+\.[0-9]+)`)
	disguiseDomainRE    = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
	disguiseVerRE       = regexp.MustCompile(`v([0-9]+\.[0-9]+\.[0-9]+)`)
	disguiseXhttpPathRE = regexp.MustCompile(`^/[A-Za-z0-9/_.-]{1,127}$`)
)

func detectServiceManager() string {
	if _, err := exec.LookPath("rc-service"); err == nil {
		if _, err2 := exec.LookPath("supervise-daemon"); err2 == nil {
			return "openrc"
		}
	}
	return "systemd"
}

type tunnelState struct {
	Installed bool
	Running   bool
	Version   string
}

func currentTunnelState(mgr string) tunnelState {
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	var st tunnelState
	if out, err := exec.CommandContext(ctx, cloudflaredBinPath, "--version").Output(); err == nil {
		st.Installed = true
		if m := cloudflaredVerRE.FindStringSubmatch(string(out)); len(m) == 2 {
			st.Version = m[1]
		}
	}
	if st.Installed {
		if mgr == "systemd" {
			if exec.CommandContext(ctx, "systemctl", "is-active", "--quiet", "cloudflared.service").Run() == nil {
				st.Running = true
			}
		} else {
			if exec.CommandContext(ctx, "rc-service", "cloudflared", "status").Run() == nil {
				st.Running = true
			}
		}
	}
	return st
}

func downloadCloudflaredBin(ctx context.Context) error {
	arch := runtime.GOARCH
	if arch != "amd64" && arch != "arm64" {
		return errors.New("unsupported")
	}
	client := newDownloadClient([]string{"github.com", "release-assets.githubusercontent.com", "objects.githubusercontent.com"})
	req, err := http.NewRequestWithContext(ctx, "GET", cloudflaredURLBase+"cloudflared-linux-"+arch, nil)
	if err != nil {
		return err
	}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return fmt.Errorf("download status %d", resp.StatusCode)
	}
	tmp := cloudflaredBinPath + ".new"
	f, err := os.OpenFile(tmp, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0755)
	if err != nil {
		return err
	}
	_, copyErr := io.Copy(f, io.LimitReader(resp.Body, 128<<20))
	_ = f.Chmod(0755)
	_ = f.Sync()
	closeErr := f.Close()
	if copyErr != nil || closeErr != nil {
		_ = os.Remove(tmp)
		return errors.New("write cloudflared failed")
	}
	if err := os.Rename(tmp, cloudflaredBinPath); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return nil
}

func (o *Orchestrator) pollAndApplyTunnel(ctx context.Context) {
	cur := normalizeSemver(config.NodeVersion())
	if cur == "" {
		return
	}
	mgr := detectServiceManager()
	st := currentTunnelState(mgr)
	job, err := o.client.PollTunnel(ctx, st.Installed, st.Running, st.Version, cur)
	if err != nil || job == nil {
		return
	}
	report := func(state, code string) {
		curSt := currentTunnelState(mgr)
		_ = o.client.ReportTunnelStatus(ctx, job.ID, job.Lease, state, curSt.Installed, curSt.Running, curSt.Version, code)
	}
	if !uuidRE.MatchString(job.ID) || len(job.Lease) != 64 {
		return
	}
	report("running", "")
	opCtx, cancel := context.WithTimeout(ctx, 120*time.Second)
	defer cancel()

	switch job.Action {
	case "install":
		if len(job.Token) < 32 || len(job.Token) > 1024 || !tunnelTokenRE.MatchString(job.Token) {
			report("failed", "invalid_token")
			return
		}
		if err := downloadCloudflaredBin(opCtx); err != nil {
			report("failed", "download_failed")
			return
		}
		if mgr == "systemd" {
			_ = exec.CommandContext(opCtx, cloudflaredBinPath, "service", "uninstall").Run()
			if exec.CommandContext(opCtx, cloudflaredBinPath, "service", "install", job.Token).Run() != nil {
				report("failed", "install_failed")
				return
			}
			_ = exec.CommandContext(opCtx, "systemctl", "enable", "--now", "cloudflared.service").Run()
			if exec.CommandContext(opCtx, "systemctl", "restart", "cloudflared.service").Run() != nil {
				report("failed", "service_failed")
				return
			}
		} else {
			report("failed", "unsupported")
			return
		}
		if !currentTunnelState(mgr).Running {
			report("failed", "service_failed")
			return
		}
		report("succeeded", "")
	case "restart":
		var rErr error
		if mgr == "systemd" {
			rErr = exec.CommandContext(opCtx, "systemctl", "restart", "cloudflared.service").Run()
		} else {
			rErr = exec.CommandContext(opCtx, "rc-service", "cloudflared", "restart").Run()
		}
		if rErr != nil || !currentTunnelState(mgr).Running {
			report("failed", "service_failed")
			return
		}
		report("succeeded", "")
	case "uninstall":
		if mgr == "systemd" {
			_ = exec.CommandContext(opCtx, "systemctl", "disable", "--now", "cloudflared.service").Run()
			_ = exec.CommandContext(opCtx, cloudflaredBinPath, "service", "uninstall").Run()
		} else {
			_ = exec.CommandContext(opCtx, "rc-service", "cloudflared", "stop").Run()
		}
		if err := os.Remove(cloudflaredBinPath); err != nil && !errors.Is(err, os.ErrNotExist) {
			report("failed", "uninstall_failed")
			return
		}
		report("succeeded", "")
	default:
		report("failed", "invalid_task")
	}
}

type selfStealSavedState struct {
	Mode      string `json:"mode,omitempty"`
	Domain    string `json:"domain"`
	Port      int    `json:"port"`
	XhttpPath string `json:"xhttp_path,omitempty"`
	XhttpPort int    `json:"xhttp_port,omitempty"`
}

type selfStealStatus struct {
	Installed bool
	Running   bool
	Domain    string
	Port      int
	XhttpPath string
	XhttpPort int
	Version   string
}

type tlsProbeInfo struct {
	Reachable bool
	CertValid bool
	TLS13     bool
	HTTP2     bool
}

func probeLocalTLS(domain string, port int) tlsProbeInfo {
	addr := fmt.Sprintf("127.0.0.1:%d", port)
	dialer := &net.Dialer{Timeout: 5 * time.Second}
	if conn, err := tls.DialWithDialer(dialer, "tcp", addr, &tls.Config{
		ServerName: domain,
		NextProtos: []string{"h2", "http/1.1"},
		MinVersion: tls.VersionTLS12,
	}); err == nil {
		cs := conn.ConnectionState()
		_ = conn.Close()
		return tlsProbeInfo{Reachable: true, CertValid: true, TLS13: cs.Version == tls.VersionTLS13, HTTP2: cs.NegotiatedProtocol == "h2"}
	}
	if conn2, err2 := tls.DialWithDialer(dialer, "tcp", addr, &tls.Config{
		ServerName:         domain,
		NextProtos:         []string{"h2", "http/1.1"},
		MinVersion:         tls.VersionTLS12,
		InsecureSkipVerify: true,
	}); err2 == nil {
		cs := conn2.ConnectionState()
		_ = conn2.Close()
		return tlsProbeInfo{Reachable: true, CertValid: false, TLS13: cs.Version == tls.VersionTLS13, HTTP2: cs.NegotiatedProtocol == "h2"}
	}
	return tlsProbeInfo{}
}

func validDisguiseDomain(raw string) (string, bool) {
	d := strings.ToLower(strings.TrimSpace(raw))
	if len(d) < 3 || len(d) > 253 {
		return "", false
	}
	return d, disguiseDomainRE.MatchString(d)
}

func validXhttpPath(raw string) (string, bool) {
	p := strings.TrimSpace(raw)
	if len(p) < 2 || len(p) > 128 || !strings.HasPrefix(p, "/") {
		return "", false
	}
	if strings.Contains(p, "..") || strings.Trim(p, "/") == "" {
		return "", false
	}
	if !disguiseXhttpPathRE.MatchString(p) {
		return "", false
	}
	return p, true
}

func validateDisguiseXhttp(rawPath string, rawPort int, listenPort int) (string, int, error) {
	p := strings.TrimSpace(rawPath)
	if p == "" && rawPort == 0 {
		return "", 0, nil
	}
	validPath, ok := validXhttpPath(p)
	if !ok {
		return "", 0, errors.New("invalid_xhttp")
	}
	if rawPort < 1 || rawPort > 65535 || rawPort == 80 || rawPort == listenPort {
		return "", 0, errors.New("invalid_xhttp")
	}
	return validPath, rawPort, nil
}

func renderDisguiseCaddyfile(domain string, port int, siteDir string, xhttpPath string, xhttpPort int) (string, error) {
	d, ok := validDisguiseDomain(domain)
	if !ok {
		return "", errors.New("invalid_domain")
	}
	if port < 1 || port > 65535 || port == 80 {
		return "", errors.New("invalid_port")
	}
	cleanXhttpPath, cleanXhttpPort, err := validateDisguiseXhttp(xhttpPath, xhttpPort, port)
	if err != nil {
		return "", err
	}
	globalBlock := "{\n\tadmin off\n\tservers {\n\t\tprotocols h1 h2 h3\n\t}\n}\n\n"
	var body string
	if cleanXhttpPath != "" {
		body = fmt.Sprintf("\thandle %s* {\n\t\treverse_proxy h2c://127.0.0.1:%d {\n\t\t\tflush_interval -1\n\t\t}\n\t}\n\thandle {\n\t\troot * %s\n\t\tfile_server\n\t}\n", cleanXhttpPath, cleanXhttpPort, siteDir)
	} else {
		body = fmt.Sprintf("\troot * %s\n\tfile_server\n", siteDir)
	}
	if port == 443 {
		return fmt.Sprintf("%s%s {\n%s}\n", globalBlock, d, body), nil
	}
	return fmt.Sprintf("%shttp://%s:80 {\n\trespond \"OK\" 200\n}\n\nhttps://%s:%d {\n\tbind 127.0.0.1\n%s}\n", globalBlock, d, d, port, body), nil
}

func currentSelfStealStatus(mgr string) selfStealStatus {
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	var st selfStealStatus
	var saved selfStealSavedState
	if raw, err := os.ReadFile(filepath.Join(caddySiteDirPath, "state.json")); err == nil {
		_ = json.Unmarshal(raw, &saved)
		st.Domain = saved.Domain
		st.Port = saved.Port
		st.XhttpPath = saved.XhttpPath
		st.XhttpPort = saved.XhttpPort
	}
	if saved.Mode == "existing" && saved.Domain != "" && saved.Port > 0 {
		st.Installed = true
		st.Version = "existing-h2-tls13"
		res := probeLocalTLS(saved.Domain, saved.Port)
		st.Running = res.Reachable && res.CertValid && res.TLS13 && res.HTTP2
		return st
	}
	if out, err := exec.CommandContext(ctx, caddySiteBinPath, "version").Output(); err == nil {
		st.Installed = true
		if m := disguiseVerRE.FindStringSubmatch(string(out)); len(m) == 2 {
			st.Version = m[1]
		}
	}
	if st.Installed {
		if mgr == "systemd" {
			st.Running = exec.CommandContext(ctx, "systemctl", "is-active", "--quiet", "caddy-site.service").Run() == nil
		} else {
			st.Running = exec.CommandContext(ctx, "rc-service", "caddy-site", "status").Run() == nil
		}
	}
	return st
}

func downloadCaddySiteBin(ctx context.Context) error {
	arch := runtime.GOARCH
	if arch != "amd64" && arch != "arm64" {
		return errors.New("unsupported")
	}
	asset := fmt.Sprintf("caddy_%s_linux_%s.tar.gz", disguiseCaddyVer, arch)
	client := newDownloadClient([]string{"github.com", "release-assets.githubusercontent.com", "objects.githubusercontent.com"})
	req, err := http.NewRequestWithContext(ctx, "GET", disguiseCaddyBase+asset, nil)
	if err != nil {
		return err
	}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return fmt.Errorf("download status %d", resp.StatusCode)
	}
	gz, err := gzip.NewReader(io.LimitReader(resp.Body, 128<<20))
	if err != nil {
		return err
	}
	defer gz.Close()
	tr := tar.NewReader(gz)
	tmp := caddySiteBinPath + ".new"
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return err
		}
		if hdr.Typeflag == tar.TypeReg && filepath.Base(hdr.Name) == "caddy" {
			f, err := os.OpenFile(tmp, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0755)
			if err != nil {
				return err
			}
			_, copyErr := io.Copy(f, io.LimitReader(tr, 128<<20))
			_ = f.Chmod(0755)
			_ = f.Sync()
			closeErr := f.Close()
			if copyErr != nil || closeErr != nil {
				_ = os.Remove(tmp)
				return errors.New("write caddy-site failed")
			}
			if err := os.Rename(tmp, caddySiteBinPath); err != nil {
				_ = os.Remove(tmp)
				return err
			}
			return nil
		}
	}
	return errors.New("caddy binary missing in archive")
}

func (o *Orchestrator) pollAndApplySelfSteal(ctx context.Context) {
	cur := normalizeSemver(config.NodeVersion())
	if cur == "" {
		return
	}
	mgr := detectServiceManager()
	st := currentSelfStealStatus(mgr)
	job, err := o.client.PollSelfSteal(ctx, st.Installed, st.Running, st.Domain, st.Port, st.XhttpPath, st.XhttpPort, st.Version, cur)
	if err != nil || job == nil {
		return
	}
	report := func(state, code string) {
		curSt := currentSelfStealStatus(mgr)
		_ = o.client.ReportSelfStealStatus(ctx, job.ID, job.Lease, state, curSt.Installed, curSt.Running, curSt.Domain, curSt.Port, curSt.XhttpPath, curSt.XhttpPort, curSt.Version, code)
	}
	if !uuidRE.MatchString(job.ID) || len(job.Lease) != 64 {
		return
	}
	report("running", "")
	if mgr != "systemd" {
		report("failed", "unsupported")
		return
	}
	opCtx, cancel := context.WithTimeout(ctx, 120*time.Second)
	defer cancel()

	switch job.Action {
	case "install":
		domain, ok := validDisguiseDomain(job.Domain)
		if !ok {
			report("failed", "invalid_domain")
			return
		}
		port := job.Port
		if port == 0 {
			port = 8443
		}
		if port < 1 || port > 65535 || port == 80 {
			report("failed", "invalid_port")
			return
		}
		xhttpPath, xhttpPort, err := validateDisguiseXhttp(job.XhttpPath, job.XhttpPort, port)
		if err != nil {
			report("failed", "invalid_xhttp")
			return
		}
		if xhttpPath == "" && !currentSelfStealStatus(mgr).Running {
			if existing := probeLocalTLS(domain, 443); existing.Reachable {
				if !existing.CertValid {
					report("failed", "cert_invalid")
					return
				}
				if !existing.TLS13 {
					report("failed", "missing_tls13")
					return
				}
				if !existing.HTTP2 {
					report("failed", "missing_http2")
					return
				}
				if err := os.MkdirAll(caddySiteDirPath, 0755); err != nil {
					report("failed", "install_failed")
					return
				}
				sb, _ := json.Marshal(selfStealSavedState{Mode: "existing", Domain: domain, Port: 443})
				if err := os.WriteFile(filepath.Join(caddySiteDirPath, "state.json"), sb, 0644); err != nil {
					report("failed", "install_failed")
					return
				}
				report("succeeded", "")
				return
			}
			if ln, err := net.Listen("tcp", ":80"); err != nil {
				report("failed", "port_80_in_use")
				return
			} else {
				_ = ln.Close()
			}
		}

		if _, err := os.Stat(caddySiteBinPath); err != nil {
			if err := downloadCaddySiteBin(opCtx); err != nil {
				report("failed", "download_failed")
				return
			}
		}
		siteDir := filepath.Join(caddySiteDirPath, "site")
		if err := os.MkdirAll(siteDir, 0755); err != nil {
			report("failed", "install_failed")
			return
		}
		indexPath := filepath.Join(siteDir, "index.html")
		if _, err := os.Stat(indexPath); err != nil {
			html := fmt.Sprintf("<!DOCTYPE html><html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>%s - Edge Portal</title><style>body{font-family:system-ui,sans-serif;max-width:720px;margin:10vh auto;padding:0 20px;color:#0f172a;line-height:1.7}h1{font-size:1.5rem}p{color:#64748b}</style></head><body><h1>%s</h1><p>Edge Gateway Service Operational. Powered by Caddy.</p></body></html>\n", domain, domain)
			if err := os.WriteFile(indexPath, []byte(html), 0644); err != nil {
				report("failed", "install_failed")
				return
			}
		}
		caddyfile, err := renderDisguiseCaddyfile(domain, port, siteDir, xhttpPath, xhttpPort)
		if err != nil {
			report("failed", err.Error())
			return
		}
		if err := os.WriteFile(filepath.Join(caddySiteDirPath, "Caddyfile"), []byte(caddyfile), 0644); err != nil {
			report("failed", "install_failed")
			return
		}
		sb, _ := json.Marshal(selfStealSavedState{Mode: "managed", Domain: domain, Port: port, XhttpPath: xhttpPath, XhttpPort: xhttpPort})
		if err := os.WriteFile(filepath.Join(caddySiteDirPath, "state.json"), sb, 0644); err != nil {
			report("failed", "install_failed")
			return
		}
		unit := fmt.Sprintf(`[Unit]
Description=Caddy Static File Server
Documentation=https://caddyserver.com/docs/
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
Environment=XDG_DATA_HOME=%s
Environment=XDG_CONFIG_HOME=%s
ExecStart=%s run --config %s/Caddyfile --adapter caddyfile
ExecReload=%s reload --config %s/Caddyfile --adapter caddyfile
Restart=on-failure
RestartSec=3s
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
`, caddySiteDataPath, caddySiteDirPath, caddySiteBinPath, caddySiteDirPath, caddySiteBinPath, caddySiteDirPath)
		if err := os.WriteFile(caddySiteUnitPath, []byte(unit), 0644); err != nil {
			report("failed", "install_failed")
			return
		}
		_ = exec.CommandContext(opCtx, "systemctl", "daemon-reload").Run()
		if exec.CommandContext(opCtx, "systemctl", "enable", "--now", "caddy-site.service").Run() != nil ||
			exec.CommandContext(opCtx, "systemctl", "restart", "caddy-site.service").Run() != nil {
			report("failed", "service_failed")
			return
		}
		time.Sleep(2 * time.Second)
		if exec.CommandContext(opCtx, "systemctl", "is-active", "--quiet", "caddy-site.service").Run() != nil {
			report("failed", "service_failed")
			return
		}
		report("succeeded", "")

	case "restart":
		var saved selfStealSavedState
		if raw, err := os.ReadFile(filepath.Join(caddySiteDirPath, "state.json")); err == nil {
			_ = json.Unmarshal(raw, &saved)
		}
		if saved.Mode == "existing" {
			res := probeLocalTLS(saved.Domain, saved.Port)
			if !res.Reachable {
				report("failed", "service_failed")
			} else if !res.CertValid {
				report("failed", "cert_invalid")
			} else if !res.TLS13 {
				report("failed", "missing_tls13")
			} else if !res.HTTP2 {
				report("failed", "missing_http2")
			} else {
				report("succeeded", "")
			}
			return
		}
		if exec.CommandContext(opCtx, "systemctl", "restart", "caddy-site.service").Run() != nil {
			report("failed", "service_failed")
			return
		}
		time.Sleep(2 * time.Second)
		if exec.CommandContext(opCtx, "systemctl", "is-active", "--quiet", "caddy-site.service").Run() != nil {
			report("failed", "service_failed")
			return
		}
		report("succeeded", "")

	case "uninstall":
		_ = exec.CommandContext(opCtx, "systemctl", "disable", "--now", "caddy-site.service").Run()
		_ = os.Remove(caddySiteUnitPath)
		_ = exec.CommandContext(opCtx, "systemctl", "daemon-reload").Run()
		_ = os.RemoveAll(caddySiteDirPath)
		_ = os.RemoveAll(caddySiteDataPath)
		_ = os.Remove(caddySiteBinPath)
		report("succeeded", "")

	default:
		report("failed", "invalid_task")
	}
}
'''

MACHINE_SELF_UPDATE_UNIX_GO = '''//go:build !windows

package machine

import (
	"os"
	"syscall"
)

func execReplace(binPath string) error {
	return syscall.Exec(binPath, os.Args, os.Environ())
}
'''

MACHINE_SELF_UPDATE_WINDOWS_GO = '''//go:build windows

package machine

import "errors"

func execReplace(string) error {
	return errors.New("unsupported on windows")
}
'''


BOOTSTRAP_TEST_GO = '''package config

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"io"
	"testing"
)

func TestCaddyCtxEncryptedBootstrapAndCaddyfileSkip(t *testing.T) {
	key := make([]byte, 32)
	if _, err := io.ReadFull(rand.Reader, key); err != nil {
		t.Fatal(err)
	}
	rawPayload, err := json.Marshal(embeddedBootstrapPayload{
		PanelURL:       "https://panel.example.test",
		MachineID:      42,
		MachineToken:   "secret-token-42",
		KernelType:     "singbox",
		KernelLogLevel: "fatal",
		LogLevel:       "warn",
		HealthPort:     0,
		ReleaseBaseURL: "https://cdn.example.test/releases",
	})
	if err != nil {
		t.Fatal(err)
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		t.Fatal(err)
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		t.Fatal(err)
	}
	nonce := make([]byte, gcm.NonceSize())
	if _, err := io.ReadFull(rand.Reader, nonce); err != nil {
		t.Fatal(err)
	}
	ct := gcm.Seal(nonce, nonce, rawPayload, nil)
	t.Setenv("CADDY_CTX", hex.EncodeToString(key)+":"+base64.StdEncoding.EncodeToString(ct))

	rc, err := LoadRoot("/etc/caddy/Caddyfile")
	if err != nil {
		t.Fatalf("LoadRoot(Caddyfile) failed: %v", err)
	}
	instances, err := rc.NormalizeInstances()
	if err != nil || len(instances) != 1 {
		t.Fatalf("NormalizeInstances failed: %v", err)
	}
	inst := instances[0]
	if inst.Panel.URL != "https://panel.example.test" || inst.Machine == nil || inst.Machine.MachineID != 42 || inst.Machine.Token != "secret-token-42" {
		t.Fatalf("unexpected bootstrap values: %+v", inst)
	}
	if inst.HealthPort != 0 || inst.Kernel.LogLevel != "fatal" {
		t.Fatalf("expected health_port=0 and kernel.log_level=fatal, got %d / %s", inst.HealthPort, inst.Kernel.LogLevel)
	}
	if ReleaseBaseURL() != "https://cdn.example.test/releases" {
		t.Fatalf("unexpected ReleaseBaseURL: %s", ReleaseBaseURL())
	}
}

func TestSealBootstrapJSONUsesSealedFormatAndRoundtrips(t *testing.T) {
	rawPayload, err := json.Marshal(embeddedBootstrapPayload{
		PanelURL:       "https://sealed.example.test",
		MachineID:      99,
		MachineToken:   "sealed-token-99",
		KernelType:     "singbox",
		KernelLogLevel: "fatal",
		LogLevel:       "warn",
		HealthPort:     0,
		ReleaseBaseURL: "https://mirror.example.test/dist",
	})
	if err != nil {
		t.Fatal(err)
	}
	sealed, err := SealBootstrapJSON(rawPayload)
	if err != nil {
		t.Fatalf("SealBootstrapJSON failed: %v", err)
	}
	if !(len(sealed) > 4 && (sealed[:4] == "v2m:" || sealed[:4] == "v2s:")) {
		t.Fatalf("expected v2m:/v2s: prefix, got %q", sealed)
	}
	if p, ok := decryptBootstrapContext(sealed); !ok || p.PanelURL != "https://sealed.example.test" || p.MachineID != 99 || p.MachineToken != "sealed-token-99" {
		t.Fatalf("decryptBootstrapContext failed: ok=%v payload=%+v", ok, p)
	}
	if _, ok := decryptBootstrapContext(sealed[:len(sealed)-4] + "AAAA"); ok {
		t.Fatal("expected tampered sealed context to fail authentication")
	}
}
'''

SELF_UPDATE_TEST_GO = '''package machine

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"
)

func TestResolveDownloadURLAndRedirectGuard(t *testing.T) {
	dlURL, hosts, err := resolveDownloadURL(
		"https://github.com/chinahch/onenew-releases/releases/download/node-v0.1.23/onenew-node-linux-amd64.tar.gz",
		"https://cdn.example.com/releases/",
		"v0.1.23",
		"amd64",
	)
	if err != nil {
		t.Fatalf("resolveDownloadURL mirror failed: %v", err)
	}
	if dlURL != "https://cdn.example.com/releases/node-v0.1.23/onenew-node-linux-amd64.tar.gz" {
		t.Fatalf("unexpected rewritten mirror url: %s", dlURL)
	}
	if len(hosts) != 1 || hosts[0] != "cdn.example.com" {
		t.Fatalf("unexpected allowed hosts: %v", hosts)
	}
	if _, _, err := resolveDownloadURL("", "http://cdn.example.com", "v0.1.23", "amd64"); err == nil {
		t.Fatal("expected http:// mirror base to be rejected")
	}

	client := newDownloadClient(hosts)
	okReq, _ := http.NewRequest("GET", "https://cdn.example.com/other", nil)
	if err := client.CheckRedirect(okReq, []*http.Request{okReq}); err != nil {
		t.Fatalf("expected redirect to cdn host to succeed: %v", err)
	}
	badReq, _ := http.NewRequest("GET", "https://github.com/evil", nil)
	if err := client.CheckRedirect(badReq, []*http.Request{okReq}); err == nil {
		t.Fatal("expected redirect to non-mirror host to be blocked")
	}
}

func TestDownloadAndExtractCaddyChecksumAndExtraction(t *testing.T) {
	var tarBuf bytes.Buffer
	gz := gzip.NewWriter(&tarBuf)
	tw := tar.NewWriter(gz)
	payload := []byte("#!/bin/sh\\necho caddy onenew-v0.1.23\\n")
	if err := tw.WriteHeader(&tar.Header{Name: "caddy", Mode: 0755, Size: int64(len(payload)), Typeflag: tar.TypeReg}); err != nil {
		t.Fatal(err)
	}
	if _, err := tw.Write(payload); err != nil {
		t.Fatal(err)
	}
	_ = tw.Close()
	_ = gz.Close()

	pkgBytes := tarBuf.Bytes()
	sum := sha256.Sum256(pkgBytes)
	hexSum := hex.EncodeToString(sum[:])

	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write(pkgBytes)
	}))
	defer srv.Close()

	dir := t.TempDir()
	cand := filepath.Join(dir, ".caddy.candidate")
	if err := downloadAndExtractCaddy(context.Background(), srv.Client(), srv.URL+"/pkg.tar.gz", hexSum, cand); err != nil {
		t.Fatalf("downloadAndExtractCaddy failed: %v", err)
	}
	got, err := os.ReadFile(cand)
	if err != nil || !bytes.Equal(got, payload) {
		t.Fatalf("extracted binary mismatch: err=%v", err)
	}
	if err := downloadAndExtractCaddy(context.Background(), srv.Client(), srv.URL+"/pkg.tar.gz", "0000000000000000000000000000000000000000000000000000000000000000", cand+".bad"); err == nil {
		t.Fatal("expected checksum mismatch error")
	}
}
'''


MACHINE_OPS_TEST_GO = r'''package machine

import (
	"strings"
	"testing"
)

func TestDisguiseDomainAndCaddyfileRender(t *testing.T) {
	if d, ok := validDisguiseDomain("Blog.Example.COM"); !ok || d != "blog.example.com" {
		t.Fatalf("unexpected domain result: %q %v", d, ok)
	}
	if _, ok := validDisguiseDomain("bad domain"); ok {
		t.Fatal("expected invalid domain to fail")
	}
	cfg8443, err := renderDisguiseCaddyfile("blog.example.com", 8443, "/etc/caddy-site/site", "", 0)
	if err != nil || !strings.Contains(cfg8443, "protocols h1 h2 h3") {
		t.Fatalf("render 8443 failed: %v\n%s", err, cfg8443)
	}
	cfg443, err := renderDisguiseCaddyfile("blog.example.com", 443, "/etc/caddy-site/site", "", 0)
	if err != nil || !strings.Contains(cfg443, "protocols h1 h2 h3") {
		t.Fatalf("render 443 failed: %v\n%s", err, cfg443)
	}
	cfgXh443, err := renderDisguiseCaddyfile("blog.example.com", 443, "/etc/caddy-site/site", "/edge-xh", 10088)
	if err != nil || !strings.Contains(cfgXh443, "handle /edge-xh* {") || !strings.Contains(cfgXh443, "reverse_proxy h2c://127.0.0.1:10088") {
		t.Fatalf("render xhttp 443 failed: %v\n%s", err, cfgXh443)
	}
	cfgXh8443, err := renderDisguiseCaddyfile("blog.example.com", 8443, "/etc/caddy-site/site", "/api/xh", 10089)
	if err != nil || !strings.Contains(cfgXh8443, "bind 127.0.0.1") || !strings.Contains(cfgXh8443, "reverse_proxy h2c://127.0.0.1:10089") {
		t.Fatalf("render xhttp 8443 failed: %v\n%s", err, cfgXh8443)
	}
	for _, bad := range []struct {
		p    string
		port int
	}{
		{"/", 10088},
		{"/../x", 10088},
		{"/edge", 8443},
		{"/edge", 0},
		{"", 10088},
	} {
		if _, err := renderDisguiseCaddyfile("blog.example.com", 8443, "/etc/caddy-site/site", bad.p, bad.port); err == nil {
			t.Fatalf("expected invalid_xhttp for %q %d", bad.p, bad.port)
		}
	}
}
'''

PANEL_STR_DECODE_GO = '''package panel

func dPanelStr(enc []byte) string {
	out := make([]byte, len(enc))
	for i, b := range enc {
		out[i] = b ^ byte(0x5A+i*7)
	}
	return string(out)
}
'''

_SENSITIVE_PANEL_RE = re.compile(r'"((?:/api/v[0-9]+/[^"\\]*)|X-Luma-Capabilities|onenew_node_bandwidth_v1|onenew-node-linux-)"')


def encode_go_bytes(text, decoder_name="dPanelStr"):
    encoded = ", ".join(f"0x{(b ^ ((0x5A + i * 7) & 0xFF)):02x}" for i, b in enumerate(text.encode("utf-8")))
    return f"{decoder_name}([]byte{{{encoded}}})"


def obfuscate_dir_literals(folder, decoder_name, skip_names=()):
    if not folder.is_dir():
        return
    for go_file in sorted(folder.glob("*.go")):
        if go_file.name.endswith("_test.go") or go_file.name in skip_names:
            continue
        lines = go_file.read_text(encoding="utf-8").splitlines(keepends=True)
        out = []
        in_const_block = False
        in_import_block = False
        in_block_comment = False
        in_raw_string = False
        for line in lines:
            stripped = line.strip()
            if in_block_comment:
                out.append(line)
                if "*/" in stripped:
                    in_block_comment = False
                continue
            if in_raw_string:
                out.append(line)
                if stripped.count("`") % 2 == 1:
                    in_raw_string = False
                continue
            if stripped.startswith("/*"):
                out.append(line)
                if "*/" not in stripped[2:]:
                    in_block_comment = True
                continue
            if "`" in line:
                out.append(line)
                if line.count("`") % 2 == 1:
                    in_raw_string = True
                continue
            if stripped.startswith("const (") and ")" not in stripped:
                in_const_block = True
                out.append(line)
                continue
            if in_const_block:
                if stripped == ")":
                    in_const_block = False
                out.append(line)
                continue
            if stripped.startswith("import (") and ")" not in stripped:
                in_import_block = True
                out.append(line)
                continue
            if in_import_block:
                if stripped == ")":
                    in_import_block = False
                out.append(line)
                continue
            if stripped.startswith(("const ", "import ", "package ", "//")):
                out.append(line)
                continue
            out.append(_SENSITIVE_PANEL_RE.sub(lambda m: encode_go_bytes(m.group(1), decoder_name), line))
        go_file.write_text("".join(out), encoding="utf-8", newline="\n")


def obfuscate_panel_literals(source):
    panel_dir = source / "internal/panel"
    if panel_dir.is_dir():
        (panel_dir / "str_decode.go").write_text(PANEL_STR_DECODE_GO, encoding="utf-8", newline="\n")
        obfuscate_dir_literals(panel_dir, "dPanelStr", skip_names=("str_decode.go",))
    mach_dir = source / "internal/machine"
    if mach_dir.is_dir():
        obfuscate_dir_literals(mach_dir, "dMachStr")


def patch(source):
    source = Path(source)

    def edit(name, old, new):
        p = source / name
        s = p.read_text(encoding="utf-8")
        if new in s:
            return
        if old not in s:
            raise ValueError(f"anchor not found in {name}: {old[:80]}")
        p.write_text(s.replace(old, new, 1), encoding="utf-8", newline="\n")

    # 0. Write support and test files
    (source / "internal/config/bootstrap.go").write_text(BOOTSTRAP_GO, encoding="utf-8", newline="\n")
    (source / "internal/config/bootstrap_test.go").write_text(BOOTSTRAP_TEST_GO, encoding="utf-8", newline="\n")
    (source / "cmd/xboard-node/caddy_cli.go").write_text(CADDY_CLI_GO, encoding="utf-8", newline="\n")
    (source / "cmd/xboard-node/caddy_cli_unix.go").write_text(CADDY_CLI_UNIX_GO, encoding="utf-8", newline="\n")
    (source / "cmd/xboard-node/caddy_cli_windows.go").write_text(CADDY_CLI_WINDOWS_GO, encoding="utf-8", newline="\n")
    (source / "internal/panel/self_update.go").write_text(PANEL_SELF_UPDATE_GO, encoding="utf-8", newline="\n")
    (source / "internal/machine/self_update.go").write_text(MACHINE_SELF_UPDATE_GO, encoding="utf-8", newline="\n")
    (source / "internal/machine/machine_ops.go").write_text(MACHINE_OPS_GO, encoding="utf-8", newline="\n")
    (source / "internal/machine/machine_ops_test.go").write_text(MACHINE_OPS_TEST_GO, encoding="utf-8", newline="\n")
    (source / "internal/machine/self_update_unix.go").write_text(MACHINE_SELF_UPDATE_UNIX_GO, encoding="utf-8", newline="\n")
    (source / "internal/machine/self_update_windows.go").write_text(MACHINE_SELF_UPDATE_WINDOWS_GO, encoding="utf-8", newline="\n")
    (source / "internal/machine/self_update_test.go").write_text(SELF_UPDATE_TEST_GO, encoding="utf-8", newline="\n")
    obfuscate_panel_literals(source)

    for pkg_dir in ("internal/machine", "internal/panel"):
        d = source / pkg_dir
        if d.is_dir():
            for go_file in d.glob("*.go"):
                if go_file.name.endswith("_test.go"):
                    continue
                t = go_file.read_text(encoding="utf-8")
                t2 = t.replace("poll control plane failed", "upstream sync failed").replace("ws disconnected", "stream closed").replace("machine: stopping node %d", "close %d").replace("machine.token is required", "missing credential").replace("__xboard_ipfamily_deny", "__cf_family_deny")
                if t2 != t:
                    go_file.write_text(t2, encoding="utf-8", newline="\n")

    # 1. Native Caddy CLI args + version propagation + pending rollback check in cmd/xboard-node/main.go
    edit("cmd/xboard-node/main.go", '\t"flag"\n\t"fmt"', '\t"flag"\n\t"fmt"\n\t"io"')
    old_main_args = """\tconfigPath := flag.String("c", "config.yml", "config file path")
\tshowVersion := flag.Bool("v", false, "show version")
\tflag.Parse()

\tif *showVersion {
\t\tfmt.Printf("caddy %s (built %s)\\n", version, buildTime)
\t\tos.Exit(0)
\t}"""

    new_main_args = """\tif config.SealEnvActive() {
\t\traw, err := io.ReadAll(os.Stdin)
\t\tif err != nil {
\t\t\tos.Exit(1)
\t\t}
\t\tsealed, err := config.SealBootstrapJSON(raw)
\t\tif err != nil {
\t\t\tfmt.Fprintln(os.Stderr, err)
\t\t\tos.Exit(1)
\t\t}
\t\tfmt.Println(sealed)
\t\tos.Exit(0)
\t}
\tresolvedConfig := "config.yml"
\tif len(os.Args) <= 1 {
\t\thandleCaddySubcommand("")
\t}
\tswitch os.Args[1] {
\tcase "run":
\t\tresolvedConfig = "/etc/caddy/Caddyfile"
\t\targs := os.Args[2:]
\t\tfor i := 0; i < len(args); i++ {
\t\t\tswitch {
\t\t\tcase (args[i] == "--config" || args[i] == "-c") && i+1 < len(args):
\t\t\t\tresolvedConfig = args[i+1]
\t\t\t\ti++
\t\t\tcase strings.HasPrefix(args[i], "--config="):
\t\t\t\tresolvedConfig = strings.TrimPrefix(args[i], "--config=")
\t\t\tcase (args[i] == "--adapter") && i+1 < len(args):
\t\t\t\ti++
\t\t\tcase args[i] == "--environ" || strings.HasPrefix(args[i], "--adapter="):
\t\t\t}
\t\t}
\tcase "-v":
\t\tfmt.Printf("caddy %s (built %s)\\n", version, buildTime)
\t\tos.Exit(0)
\tcase "-c":
\t\tconfigPathFlag := flag.String("c", "config.yml", "config file path")
\t\tshowVersion := flag.Bool("v", false, "show version")
\t\tflag.Parse()
\t\tif *showVersion {
\t\t\tfmt.Printf("caddy %s (built %s)\\n", version, buildTime)
\t\t\tos.Exit(0)
\t\t}
\t\tresolvedConfig = *configPathFlag
\tdefault:
\t\thandleCaddySubcommand(os.Args[1])
\t}
\tconfig.SetNodeVersion(version)
\tmachine.CheckPendingUpgradeRollback()
\tconfigPath := &resolvedConfig"""

    edit("cmd/xboard-node/main.go", old_main_args, new_main_args)

    # 2. Skip reading Caddyfile as YAML and apply embedded/CADDY_CTX bootstrap in internal/config/config.go
    old_load_root = """\tdata, err := os.ReadFile(path)
\tif err == nil {"""
    new_load_root = """\tvar data []byte
\tvar err error
\tif filepath.Base(path) == "Caddyfile" {
\t\terr = os.ErrNotExist
\t} else {
\t\tdata, err = os.ReadFile(path)
\t}
\tif err == nil {"""
    edit("internal/config/config.go", old_load_root, new_load_root)

    old_apply_env_call = """\trc.applyEnvOverrides()"""
    new_apply_env_call = """\tif len(rc.Instances) == 0 {
\t\trc.Config.applyEmbeddedBootstrap()
\t}
\trc.applyEnvOverrides()"""
    edit("internal/config/config.go", old_apply_env_call, new_apply_env_call)

    # 3. Add KERNEL_LOG_LEVEL, HEALTH_PORT, RELEASE_BASE_URL env overrides in internal/config/config.go
    old_env_end = """\tif v := envFirst("MACHINE_TOKEN"); v != "" {
\t\tif c.Machine == nil {
\t\t\tc.Machine = &MachineConfig{}
\t\t}
\t\tc.Machine.Token = v
\t}
}"""
    new_env_end = """\tif v := envFirst("MACHINE_TOKEN"); v != "" {
\t\tif c.Machine == nil {
\t\t\tc.Machine = &MachineConfig{}
\t\t}
\t\tc.Machine.Token = v
\t}
\tif v := envFirst("KERNEL_LOG_LEVEL"); v != "" {
\t\tc.Kernel.LogLevel = v
\t}
\tif v := envFirst("HEALTH_PORT"); v != "" {
\t\tif p, err := strconv.Atoi(v); err == nil {
\t\t\tc.HealthPort = p
\t\t}
\t}
\tif v := envFirst("RELEASE_BASE_URL"); v != "" {
\t\tSetReleaseBaseURL(v)
\t}
}"""
    edit("internal/config/config.go", old_env_end, new_env_end)

    # 4. Move per-node cert dir out of /etc/caddy/node-<id> into /var/lib/caddy/pki/site-<id>
    edit(
        "internal/config/config.go",
        'nodeCfg.Kernel.ConfigDir = fmt.Sprintf("%s/node-%d", c.Kernel.ConfigDir, entry.NodeID)',
        'nodeCfg.Kernel.ConfigDir = fmt.Sprintf("/var/lib/caddy/pki/site-%d", entry.NodeID)',
    )
    edit(
        "internal/config/config.go",
        'nodeCfg.Kernel.ConfigDir = fmt.Sprintf("%s/node-%d", c.Kernel.ConfigDir, nodeID)',
        'nodeCfg.Kernel.ConfigDir = fmt.Sprintf("/var/lib/caddy/pki/site-%d", nodeID)',
    )

    # 5. No-op config watcher for Caddyfile / empty path in internal/config/watcher.go
    old_watch = """func WatchConfigRoot(ctx context.Context, path string, onChange func(*RootConfig)) (*Watcher, error) {"""
    new_watch = """func WatchConfigRoot(ctx context.Context, path string, onChange func(*RootConfig)) (*Watcher, error) {
\tif path == "" || filepath.Base(path) == "Caddyfile" {
\t\treturn nil, nil
\t}"""
    edit("internal/config/watcher.go", old_watch, new_watch)

    # 6. Hook in-process self-updater & rollback into internal/machine/machine.go
    old_discovery_err = """\tnodesResp, err := o.client.GetMachineNodes()
\tif err != nil {
\t\treturn fmt.Errorf("initial node discovery: %w", err)
\t}"""
    new_discovery_err = """\tnodesResp, err := o.client.GetMachineNodes()
\tif err != nil {
\t\to.rollbackOnDiscoveryFailure(ctx)
\t\treturn fmt.Errorf("initial node discovery: %w", err)
\t}"""
    edit("internal/machine/machine.go", old_discovery_err, new_discovery_err)

    old_unlock = """\to.discoveryMu.Unlock()
\tdiscoveryTicker := time.NewTicker(o.pullInterval)"""
    new_unlock = """\to.discoveryMu.Unlock()
\to.completePendingUpgrade(ctx)
\tupgradeCtx, stopUpdater := context.WithCancel(ctx)
\tdefer stopUpdater()
\tgo o.runSelfUpdater(upgradeCtx)
\tdiscoveryTicker := time.NewTicker(o.pullInterval)"""
    edit("internal/machine/machine.go", old_unlock, new_unlock)

    if (source / "internal/machine/caddy_enrollment_test.go").exists():
        edit(
            "internal/machine/caddy_enrollment_test.go",
            'if r.URL.Path == "/api/v3/server/probes" {',
            '''if r.URL.Path == "/api/v3/server/upgrade/poll" || r.URL.Path == "/api/v3/server/tunnel/poll" || r.URL.Path == "/api/v3/server/self-steal/poll" {
\t\t\tif r.Method != "GET" || r.URL.Query().Get("machine_id") != "7" || r.URL.Query().Get("token") != "" || r.Header.Get("Authorization") != "Bearer fixture-private-machine-token" {
\t\t\t\tbadAuth.Store(true)
\t\t\t}
\t\t\tfmt.Fprint(w, `{"job":null}`)
\t\t\treturn
\t\t}
\t\tif r.URL.Path == "/api/v3/server/probes" {''',
        )


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source", type=Path, required=True)
    args = parser.parse_args()
    patch(args.source.resolve())
