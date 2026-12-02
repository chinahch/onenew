package xray

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/pem"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"runtime"
	"strconv"
	"testing"
	"time"

	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/kernel/singbox"
	"github.com/cedar2025/xboard-node/internal/model"
	"github.com/xtls/xray-core/transport/internet/splithttp"
	"golang.org/x/net/proxy"
)

// Exercise the actual two kernels used by machine-mode XHTTP/HY2 nodes.
// No sleeps or retries: Stop must release the socket before returning.
func TestOnenewXHTTPHysteria2SamePortSwitch(t *testing.T) {
	for _, alpn := range []string{"h2", "h3"} {
		t.Run(alpn, func(t *testing.T) {
			reservation, err := net.ListenPacket("udp", "127.0.0.1:0")
			if err != nil {
				t.Fatal(err)
			}
			port := reservation.LocalAddr().(*net.UDPAddr).Port
			reservation.Close()
			users := []model.UserSpec{{ID: 1, UUID: "00000000-0000-4000-8000-000000000001"}}
			cert := lumaTestCert(t)
			x := New(config.KernelConfig{Type: "xray", LogLevel: "error", ConfigDir: t.TempDir()})
			h := singbox.New(config.KernelConfig{Type: "singbox", LogLevel: "error", ConfigDir: t.TempDir()})
			defer x.Stop()
			defer h.Stop()
			xhttp := &model.NodeSpec{Protocol: "vless", Network: "xhttp", ListenIP: "127.0.0.1", ServerPort: port, TLS: 1,
				NetworkSettings: map[string]any{"path": "/lifecycle", "mode": "auto", "alpn": alpn}}
			hy2 := &model.NodeSpec{Protocol: "hysteria", Version: 2, ListenIP: "127.0.0.1", ServerPort: port}

			for cycle := 0; cycle < 3; cycle++ {
				if err := x.Start(xhttp, users, cert); err != nil {
					t.Fatalf("cycle %d start XHTTP: %v", cycle, err)
				}
				x.Stop()
				if err := h.Start(hy2, users, cert); err != nil {
					t.Fatalf("cycle %d XHTTP -> HY2 left old listener bound: %v", cycle, err)
				}
				h.Stop()
			}
			// Verify both transports are available after the final explicit stop.
			udp, err := net.ListenPacket("udp", "127.0.0.1:"+strconv.Itoa(port))
			if err != nil {
				t.Fatal(err)
			}
			udp.Close()
			tcp, err := net.Listen("tcp", "127.0.0.1:"+strconv.Itoa(port))
			if err != nil {
				t.Fatal(err)
			}
			tcp.Close()
		})
	}
}

// Repeated XHTTP H3 probes must evict globalDialerMap entries and close QUIC/UDP sockets.
func TestOnenewXHTTPH3ProbeClosesDialerAndUDPSockets(t *testing.T) {
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte("ok"))
	}))
	defer target.Close()

	reservation, err := net.ListenPacket("udp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	serverPort := reservation.LocalAddr().(*net.UDPAddr).Port
	reservation.Close()

	uuid := "00000000-0000-4000-8000-000000000002"
	users := []model.UserSpec{{ID: 1, UUID: uuid}}
	cert := lumaTestCert(t)
	srv := New(config.KernelConfig{Type: "xray", LogLevel: "error", ConfigDir: t.TempDir()})
	defer srv.Stop()

	spec := &model.NodeSpec{
		Protocol:        "vless",
		Network:         "xhttp",
		ListenIP:        "127.0.0.1",
		ServerPort:      serverPort,
		TLS:             1,
		NetworkSettings: map[string]any{"path": "/probe-h3", "mode": "auto", "alpn": "h3"},
		CustomRoutes:    []map[string]any{{"type": "field", "ip": []string{"127.0.0.0/8"}, "outboundTag": "direct"}},
	}
	if err := srv.Start(spec, users, cert); err != nil {
		t.Fatalf("start XHTTP H3 server: %v", err)
	}

	block, _ := pem.Decode(cert.CertPEM)
	if block == nil {
		t.Fatal("failed to decode test cert PEM")
	}
	certSum := sha256.Sum256(block.Bytes)

	probeOut := model.OutboundConfig{
		Tag:      "probe-h3",
		Protocol: "vless",
		Settings: map[string]any{
			"vnext": []any{map[string]any{
				"address": "127.0.0.1",
				"port":    serverPort,
				"users":   []any{map[string]any{"id": uuid, "encryption": "none"}},
			}},
		},
		StreamSettings: map[string]any{
			"network":  "xhttp",
			"security": "tls",
			"tlsSettings": map[string]any{
				"serverName":           "localhost",
				"pinnedPeerCertSha256": hex.EncodeToString(certSum[:]),
				"alpn":                 []any{"h3"},
			},
			"xhttpSettings": map[string]any{
				"path": "/probe-h3",
				"mode": "auto",
			},
		},
	}

	runOneProbe := func() {
		l, err := net.Listen("tcp", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		probePort := l.Addr().(*net.TCPAddr).Port
		l.Close()

		closeProbe, err := StartProbe(probePort, probeOut)
		if err != nil {
			t.Fatalf("StartProbe: %v", err)
		}
		defer closeProbe()

		d, err := proxy.SOCKS5("tcp", fmt.Sprintf("127.0.0.1:%d", probePort), nil, &net.Dialer{Timeout: 5 * time.Second})
		if err != nil {
			t.Fatalf("SOCKS5 dialer: %v", err)
		}
		cd := d.(proxy.ContextDialer)
		tr := &http.Transport{DialContext: cd.DialContext, DisableKeepAlives: true}
		defer tr.CloseIdleConnections()
		client := &http.Client{Transport: tr, Timeout: 5 * time.Second}
		resp, err := client.Get(target.URL)
		if err != nil {
			t.Fatalf("probe GET over XHTTP H3: %v", err)
		}
		body, _ := io.ReadAll(resp.Body)
		resp.Body.Close()
		if resp.StatusCode != http.StatusOK || string(body) != "ok" {
			t.Fatalf("unexpected probe response: %d %q", resp.StatusCode, string(body))
		}
	}

	// Warm up one probe so baseline reflects steady-state runtime goroutines.
	runOneProbe()
	time.Sleep(200 * time.Millisecond)
	runtime.GC()

	baseDialers := splithttp.GlobalDialerCount()
	if baseDialers != 0 {
		t.Fatalf("expected 0 cached splithttp dialers after probe close, got %d", baseDialers)
	}
	baseGoroutines := runtime.NumGoroutine()
	baseFDs := countOpenFDs()

	for i := 0; i < 6; i++ {
		runOneProbe()
		if got := splithttp.GlobalDialerCount(); got != 0 {
			t.Fatalf("cycle %d leaked splithttp dialer entries: got %d, want 0", i, got)
		}
	}

	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		runtime.GC()
		if runtime.NumGoroutine() <= baseGoroutines+8 && (baseFDs < 0 || countOpenFDs() <= baseFDs+2) {
			break
		}
		time.Sleep(100 * time.Millisecond)
	}
	if got := runtime.NumGoroutine(); got > baseGoroutines+8 {
		t.Fatalf("XHTTP H3 probes leaked goroutines: baseline=%d after_6_probes=%d", baseGoroutines, got)
	}
	if baseFDs >= 0 {
		if got := countOpenFDs(); got > baseFDs+2 {
			t.Fatalf("XHTTP H3 probes leaked file descriptors: baseline=%d after_6_probes=%d", baseFDs, got)
		}
	}
}

func countOpenFDs() int {
	entries, err := os.ReadDir("/proc/self/fd")
	if err != nil {
		return -1
	}
	return len(entries)
}
