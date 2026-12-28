package main

import (
	"bytes"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
)

func writeTestCurlCfg(t *testing.T, dir, reportURL, token string) string {
	t.Helper()
	p := filepath.Join(dir, "traffic.curl")
	content := "url = \"" + reportURL + "\"\n" +
		"header = \"Authorization: Bearer " + token + "\"\n" +
		"header = \"Content-Type: application/json\"\n"
	if err := os.WriteFile(p, []byte(content), 0o600); err != nil {
		t.Fatalf("write curl cfg: %v", err)
	}
	return p
}

func TestParseCurlConfig(t *testing.T) {
	dir := t.TempDir()
	p := filepath.Join(dir, "test.curl")
	raw := `# comment line
url = "https://panel.example/api/onenew/yamabiko/node/27/traffic"
header = "Authorization: Bearer tok_abc123"
header = "Content-Type: application/json"
`
	if err := os.WriteFile(p, []byte(raw), 0o600); err != nil {
		t.Fatal(err)
	}
	u, hdrs, err := parseCurlConfig(p)
	if err != nil {
		t.Fatalf("parseCurlConfig error: %v", err)
	}
	if u != "https://panel.example/api/onenew/yamabiko/node/27/traffic" {
		t.Fatalf("unexpected url: %q", u)
	}
	if hdrs["Authorization"] != "Bearer tok_abc123" {
		t.Fatalf("unexpected auth header: %q", hdrs["Authorization"])
	}
	if hdrs["Content-Type"] != "application/json" {
		t.Fatalf("unexpected content-type: %q", hdrs["Content-Type"])
	}
}

func TestTsubasaReportZeroDeltaHeartbeat(t *testing.T) {
	dir := t.TempDir()
	stateFile := filepath.Join(dir, "state.json")

	ctrl := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_ = json.NewEncoder(w).Encode([]tsCtrlUser{
			{Name: "u1", Since: "t1", BytesFromClient: 0, BytesToClient: 0, Sessions: 2},
			{Name: "u2", Since: "t1", BytesFromClient: 0, BytesToClient: 0, Sessions: 0},
			{Name: "peer_manual", Since: "t1", BytesFromClient: 500, BytesToClient: 600, Sessions: 1},
		})
	}))
	defer ctrl.Close()

	var gotRaw string
	var gotAuth string
	panel := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotAuth = r.Header.Get("Authorization")
		var buf bytes.Buffer
		_, _ = buf.ReadFrom(r.Body)
		gotRaw = buf.String()
		_, _ = w.Write([]byte(`{"ok":true}`))
	}))
	defer panel.Close()

	curlCfg := writeTestCurlCfg(t, dir, panel.URL, "secret-tok")
	if err := runTsubasaReport(ctrl.URL, stateFile, curlCfg); err != nil {
		t.Fatalf("runTsubasaReport error: %v", err)
	}
	if gotAuth != "Bearer secret-tok" {
		t.Fatalf("expected Bearer secret-tok, got %q", gotAuth)
	}
	if !strings.Contains(gotRaw, `"users":[]`) {
		t.Fatalf("expected empty JSON array users:[], got %s", gotRaw)
	}
	var body tsPostBody
	if err := json.Unmarshal([]byte(gotRaw), &body); err != nil {
		t.Fatalf("decode posted body: %v (%s)", err, gotRaw)
	}
	if body.BatchID != "" {
		t.Fatalf("expected empty batch_id for heartbeat, got %q", body.BatchID)
	}
	if body.OnlineCount == nil || *body.OnlineCount != 2 {
		t.Fatalf("expected online_count=2 (u1 + peer_manual), got %v", body.OnlineCount)
	}
}

func TestTsubasaReportMonotonicResetAndLostAckRetry(t *testing.T) {
	dir := t.TempDir()
	stateFile := filepath.Join(dir, "state.json")

	var mu sync.Mutex
	ctrlUsers := []tsCtrlUser{
		{Name: "u10", Since: "s1", BytesFromClient: 100, BytesToClient: 200, Sessions: 1},
	}
	ctrl := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		snap := append([]tsCtrlUser(nil), ctrlUsers...)
		mu.Unlock()
		_ = json.NewEncoder(w).Encode(snap)
	}))
	defer ctrl.Close()

	failNext := true
	var posts []tsPostBody
	panel := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var b tsPostBody
		_ = json.NewDecoder(r.Body).Decode(&b)
		mu.Lock()
		posts = append(posts, b)
		shouldFail := failNext
		mu.Unlock()
		if shouldFail {
			w.WriteHeader(http.StatusInternalServerError)
			_, _ = w.Write([]byte(`{"ok":false}`))
			return
		}
		_, _ = w.Write([]byte(`{"ok":true}`))
	}))
	defer panel.Close()

	curlCfg := writeTestCurlCfg(t, dir, panel.URL, "tok")

	// Tick 1: 100/200 sampled, POST fails -> pending saved.
	if err := runTsubasaReport(ctrl.URL, stateFile, curlCfg); err != nil {
		t.Fatalf("tick 1: %v", err)
	}
	if len(posts) != 1 || len(posts[0].BatchID) != 32 {
		t.Fatalf("expected 1 post with 32-hex batch_id, got %+v", posts)
	}
	firstBatchID := posts[0].BatchID

	// Counter grows to 150/260 while Tick 1 is still unacknowledged -> Tick 2 must fold 50/60 into backlog AND retry exact same batch_id!
	mu.Lock()
	ctrlUsers = []tsCtrlUser{
		{Name: "u10", Since: "s1", BytesFromClient: 150, BytesToClient: 260, Sessions: 1},
	}
	failNext = false
	mu.Unlock()
	if err := runTsubasaReport(ctrl.URL, stateFile, curlCfg); err != nil {
		t.Fatalf("tick 2: %v", err)
	}
	if len(posts) != 2 || posts[1].BatchID != firstBatchID {
		t.Fatalf("expected retry with same batch_id %s, got %+v", firstBatchID, posts)
	}
	if posts[1].Users[0].U != 100 || posts[1].Users[0].D != 200 {
		t.Fatalf("expected retried payload 100/200, got %+v", posts[1].Users[0])
	}

	// Server restarts (since changes to s2) with 30/40 -> Tick 3 must send backlog(50/60) + reset(30/40) = 80/100!
	mu.Lock()
	ctrlUsers = []tsCtrlUser{
		{Name: "u10", Since: "s2", BytesFromClient: 30, BytesToClient: 40, Sessions: 1},
	}
	mu.Unlock()
	if err := runTsubasaReport(ctrl.URL, stateFile, curlCfg); err != nil {
		t.Fatalf("tick 3: %v", err)
	}
	if len(posts) != 3 || len(posts[2].Users) != 1 {
		t.Fatalf("expected 3rd post with 1 user, got %+v", posts)
	}
	if posts[2].Users[0].U != 80 || posts[2].Users[0].D != 100 {
		t.Fatalf("expected 80/100 after backlog+reset, got %+v", posts[2].Users[0])
	}

	// Counter drops unexpectedly with same since -> treated as reset (base 0).
	mu.Lock()
	ctrlUsers = []tsCtrlUser{
		{Name: "u10", Since: "s2", BytesFromClient: 10, BytesToClient: 5, Sessions: 0},
	}
	mu.Unlock()
	if err := runTsubasaReport(ctrl.URL, stateFile, curlCfg); err != nil {
		t.Fatalf("tick 4: %v", err)
	}
	if len(posts) != 4 || posts[3].Users[0].U != 10 || posts[3].Users[0].D != 5 {
		t.Fatalf("expected 10/5 after counter drop, got %+v", posts[3])
	}
	if posts[3].OnlineCount == nil || *posts[3].OnlineCount != 0 {
		t.Fatalf("expected online_count=0, got %v", posts[3].OnlineCount)
	}
}

func TestTsubasaReportStateMigrationsAndChunkSplit(t *testing.T) {
	dir := t.TempDir()
	ctrl := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_ = json.NewEncoder(w).Encode([]tsCtrlUser{
			{Name: "u7", Since: "s1", BytesFromClient: 120, BytesToClient: 240, Sessions: 1},
		})
	}))
	defer ctrl.Close()

	var posts []tsPostBody
	panel := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var b tsPostBody
		_ = json.NewDecoder(r.Body).Decode(&b)
		posts = append(posts, b)
		_, _ = w.Write([]byte(`{"ok":true}`))
	}))
	defer panel.Close()
	curlCfg := writeTestCurlCfg(t, dir, panel.URL, "tok")

	// 1) v1 flat watermark migration
	stV1 := filepath.Join(dir, "v1.json")
	if err := os.WriteFile(stV1, []byte(`{"u7":{"since":"s1","u":100,"d":200}}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := runTsubasaReport(ctrl.URL, stV1, curlCfg); err != nil {
		t.Fatalf("v1 migration: %v", err)
	}
	if len(posts) != 1 || posts[0].Users[0].U != 20 || posts[0].Users[0].D != 40 {
		t.Fatalf("expected delta 20/40 from v1 state, got %+v", posts)
	}

	// 2) v2 pending with next_watermark migration
	stV2 := filepath.Join(dir, "v2.json")
	v2Raw := `{"version":2,"watermark":{"u7":{"since":"s1","u":0,"d":0}},"pending":{"batch_id":"11111111111111111111111111111111","users":[{"user_id":7,"u":100,"d":200}],"next_watermark":{"u7":{"since":"s1","u":100,"d":200}}}}`
	if err := os.WriteFile(stV2, []byte(v2Raw), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := runTsubasaReport(ctrl.URL, stV2, curlCfg); err != nil {
		t.Fatalf("v2 migration tick1: %v", err)
	}
	if len(posts) != 2 || posts[1].BatchID != "11111111111111111111111111111111" {
		t.Fatalf("expected v2 pending retry, got %+v", posts[1])
	}
	if err := runTsubasaReport(ctrl.URL, stV2, curlCfg); err != nil {
		t.Fatalf("v2 migration tick2: %v", err)
	}
	if len(posts) != 3 || posts[2].Users[0].U != 20 || posts[2].Users[0].D != 40 {
		t.Fatalf("expected v2 migrated watermark delta 20/40, got %+v", posts[2])
	}

	// 3) Oversized >100 GiB pending chunk split
	stBig := filepath.Join(dir, "big.json")
	big := tsMaxChunkBytes + 50
	bigRaw, _ := json.Marshal(tsStateV3{
		Version:   3,
		Watermark: map[string]tsWatermarkEntry{"u7": {Since: "s1", U: 120, D: 240}},
		Backlog:   map[string]tsBacklogEntry{},
		Pending: &tsPendingBatch{
			BatchID: "22222222222222222222222222222222",
			Users:   []tsReportUser{{UserID: 7, U: big, D: 10}},
		},
	})
	if err := os.WriteFile(stBig, bigRaw, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := runTsubasaReport(ctrl.URL, stBig, curlCfg); err != nil {
		t.Fatalf("big split tick1: %v", err)
	}
	if len(posts) != 4 || posts[3].Users[0].U != tsMaxChunkBytes || posts[3].Users[0].D != 10 {
		t.Fatalf("expected first split chunk %d/10, got %+v", tsMaxChunkBytes, posts[3])
	}
	if err := runTsubasaReport(ctrl.URL, stBig, curlCfg); err != nil {
		t.Fatalf("big split tick2: %v", err)
	}
	if len(posts) != 5 || posts[4].Users[0].U != 50 || posts[4].Users[0].D != 0 {
		t.Fatalf("expected second split chunk 50/0, got %+v", posts[4])
	}
}
