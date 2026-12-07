"""Add diskless env/encrypted-bootstrap mode and native Caddy CLI disguise to pinned source."""
import argparse
from pathlib import Path

CADDY_FAKE_VERSION = "v2.9.1 h1:OEYiZ7DbCzAWVb6TNEkjRcSCRGHVoZsJinoDR/n9oaY="

CADDY_CLI_GO = '''package main

import (
	"fmt"
	"os"
	"syscall"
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
dep\tgithub.com/caddyserver/certmagic\tv0.21.6\th1:v1234567890abcdef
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
		_ = syscall.Exec("/usr/local/bin/caddy-site", os.Args, os.Environ())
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

BOOTSTRAP_GO = '''package config

import (
	"crypto/aes"
	"crypto/cipher"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
)

// Populated optionally at build time via -ldflags -X.
var (
	EmbeddedBootstrapKey  string
	EmbeddedBootstrapData string
)

type embeddedBootstrapPayload struct {
	PanelURL       string `json:"panel_url"`
	MachineID      int    `json:"machine_id"`
	MachineToken   string `json:"machine_token"`
	KernelType     string `json:"kernel_type"`
	KernelLogLevel string `json:"kernel_log_level"`
	LogLevel       string `json:"log_level"`
	HealthPort     int    `json:"health_port"`
}

func (c *Config) applyEmbeddedBootstrap() {
	if EmbeddedBootstrapKey == "" || EmbeddedBootstrapData == "" {
		return
	}
	key, err := hex.DecodeString(EmbeddedBootstrapKey)
	if err != nil || len(key) != 32 {
		return
	}
	raw, err := base64.StdEncoding.DecodeString(EmbeddedBootstrapData)
	if err != nil || len(raw) < 13 {
		return
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		return
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return
	}
	ns := gcm.NonceSize()
	if len(raw) <= ns {
		return
	}
	plain, err := gcm.Open(nil, raw[:ns], raw[ns:], nil)
	if err != nil {
		return
	}
	var p embeddedBootstrapPayload
	if err := json.Unmarshal(plain, &p); err != nil {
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
}
'''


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

    # 0. Write internal/config/bootstrap.go and cmd/xboard-node/caddy_cli.go
    (source / "internal/config/bootstrap.go").write_text(BOOTSTRAP_GO, encoding="utf-8", newline="\n")
    (source / "cmd/xboard-node/caddy_cli.go").write_text(CADDY_CLI_GO, encoding="utf-8", newline="\n")

    # 1. Native Caddy CLI args in cmd/xboard-node/main.go
    old_main_args = """\tconfigPath := flag.String("c", "config.yml", "config file path")
\tshowVersion := flag.Bool("v", false, "show version")
\tflag.Parse()

\tif *showVersion {
\t\tfmt.Printf("caddy %s (built %s)\\n", version, buildTime)
\t\tos.Exit(0)
\t}"""

    new_main_args = """\tresolvedConfig := "config.yml"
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
\tconfigPath := &resolvedConfig"""

    edit("cmd/xboard-node/main.go", old_main_args, new_main_args)

    # 2. Skip reading Caddyfile as YAML and apply embedded bootstrap in internal/config/config.go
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

    # 3. Add KERNEL_LOG_LEVEL and HEALTH_PORT env overrides in internal/config/config.go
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
}"""
    edit("internal/config/config.go", old_env_end, new_env_end)

    # 4. Move per-node cert dir out of /etc/caddy/node-<id> into /var/lib/caddy/pki/site-<id>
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


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source", type=Path, required=True)
    args = parser.parse_args()
    patch(args.source.resolve())
