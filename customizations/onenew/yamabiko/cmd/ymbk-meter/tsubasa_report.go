package main

import (
	"bufio"
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

const tsMaxChunkBytes int64 = 100 * 1024 * 1024 * 1024 // 100 GiB per single batch

var tsUserNameRe = regexp.MustCompile(`^u(\d+)$`)

type tsWatermarkEntry struct {
	Since string `json:"since"`
	U     int64  `json:"u"`
	D     int64  `json:"d"`
}

type tsBacklogEntry struct {
	U int64 `json:"u"`
	D int64 `json:"d"`
}

type tsReportUser struct {
	UserID int64 `json:"user_id"`
	U      int64 `json:"u"`
	D      int64 `json:"d"`
}

type tsPendingBatch struct {
	BatchID string         `json:"batch_id"`
	Users   []tsReportUser `json:"users"`
}

type tsStateV3 struct {
	Version   int                         `json:"version"`
	Watermark map[string]tsWatermarkEntry `json:"watermark"`
	Backlog   map[string]tsBacklogEntry   `json:"backlog"`
	Pending   *tsPendingBatch             `json:"pending"`
}

type tsCtrlUser struct {
	Name            string `json:"name"`
	Since           string `json:"since"`
	BytesFromClient int64  `json:"bytes_from_client"`
	BytesToClient   int64  `json:"bytes_to_client"`
	Sessions        int    `json:"sessions"`
}

type tsPostBody struct {
	BatchID     string         `json:"batch_id"`
	Users       []tsReportUser `json:"users"`
	OnlineCount *int           `json:"online_count,omitempty"`
}

type tsPostAck struct {
	OK bool `json:"ok"`
}

func parseCurlConfig(path string) (string, map[string]string, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return "", nil, err
	}
	var reportURL string
	headers := make(map[string]string)
	scanner := bufio.NewScanner(bytes.NewReader(raw))
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		eq := strings.IndexByte(line, '=')
		if eq < 0 {
			continue
		}
		key := strings.ToLower(strings.TrimSpace(line[:eq]))
		val := strings.TrimSpace(line[eq+1:])
		if len(val) >= 2 && val[0] == '"' && val[len(val)-1] == '"' {
			if unq, uerr := strconv.Unquote(val); uerr == nil {
				val = unq
			} else {
				val = val[1 : len(val)-1]
			}
		} else if len(val) >= 2 && val[0] == '\'' && val[len(val)-1] == '\'' {
			val = val[1 : len(val)-1]
		}
		switch key {
		case "url":
			if val != "" {
				reportURL = val
			}
		case "header":
			colon := strings.IndexByte(val, ':')
			if colon > 0 {
				hk := strings.TrimSpace(val[:colon])
				hv := strings.TrimSpace(val[colon+1:])
				if hk != "" {
					headers[hk] = hv
				}
			}
		}
	}
	if err := scanner.Err(); err != nil {
		return "", nil, err
	}
	if reportURL == "" {
		return "", nil, fmt.Errorf("no url found in curl config %s", path)
	}
	return reportURL, headers, nil
}

func newEmptyTsubasaState() tsStateV3 {
	return tsStateV3{
		Version:   3,
		Watermark: make(map[string]tsWatermarkEntry),
		Backlog:   make(map[string]tsBacklogEntry),
		Pending:   nil,
	}
}

func addTsubasaBacklog(backlog map[string]tsBacklogEntry, uid, du, dd int64) {
	if uid <= 0 || (du <= 0 && dd <= 0) {
		return
	}
	key := strconv.FormatInt(uid, 10)
	cur := backlog[key]
	if cur.U < 0 {
		cur.U = 0
	}
	if cur.D < 0 {
		cur.D = 0
	}
	cur.U += du
	cur.D += dd
	backlog[key] = cur
}

func loadTsubasaState(path string) (tsStateV3, bool) {
	raw, err := os.ReadFile(path)
	if err != nil || len(bytes.TrimSpace(raw)) == 0 {
		return newEmptyTsubasaState(), false
	}

	var probe struct {
		Version int `json:"version"`
	}
	if err := json.Unmarshal(raw, &probe); err != nil {
		return newEmptyTsubasaState(), false
	}

	st := newEmptyTsubasaState()
	if probe.Version == 3 {
		var v3 struct {
			Version   int                         `json:"version"`
			Watermark map[string]tsWatermarkEntry `json:"watermark"`
			Backlog   map[string]tsBacklogEntry   `json:"backlog"`
			Pending   *tsPendingBatch             `json:"pending"`
		}
		if err := json.Unmarshal(raw, &v3); err != nil {
			return newEmptyTsubasaState(), false
		}
		if v3.Watermark != nil {
			st.Watermark = v3.Watermark
		}
		if v3.Backlog != nil {
			st.Backlog = v3.Backlog
		}
		if v3.Pending != nil && v3.Pending.BatchID != "" && v3.Pending.Users != nil {
			st.Pending = v3.Pending
		}
		return st, false
	}

	if probe.Version == 2 {
		type v2Pending struct {
			BatchID       string                      `json:"batch_id"`
			Users         []tsReportUser              `json:"users"`
			NextWatermark map[string]tsWatermarkEntry `json:"next_watermark"`
		}
		var v2 struct {
			Version   int                         `json:"version"`
			Watermark map[string]tsWatermarkEntry `json:"watermark"`
			Pending   *v2Pending                  `json:"pending"`
		}
		if err := json.Unmarshal(raw, &v2); err != nil {
			return newEmptyTsubasaState(), false
		}
		if v2.Watermark != nil {
			st.Watermark = v2.Watermark
		}
		if v2.Pending != nil && v2.Pending.BatchID != "" && v2.Pending.Users != nil {
			if len(v2.Pending.NextWatermark) > 0 {
				st.Watermark = make(map[string]tsWatermarkEntry, len(v2.Pending.NextWatermark))
				for k, v := range v2.Pending.NextWatermark {
					st.Watermark[k] = v
				}
			}
			st.Pending = &tsPendingBatch{
				BatchID: v2.Pending.BatchID,
				Users:   v2.Pending.Users,
			}
		}
		return st, true
	}

	// Legacy v1 flat map: {"u1": {"since": "...", "u": 0, "d": 0}}
	var v1 map[string]tsWatermarkEntry
	if err := json.Unmarshal(raw, &v1); err == nil && v1 != nil {
		st.Watermark = v1
	}
	return st, false
}

func saveTsubasaState(path string, st tsStateV3) error {
	st.Version = 3
	if st.Watermark == nil {
		st.Watermark = make(map[string]tsWatermarkEntry)
	}
	if st.Backlog == nil {
		st.Backlog = make(map[string]tsBacklogEntry)
	}
	if st.Pending != nil && st.Pending.Users == nil {
		st.Pending.Users = []tsReportUser{}
	}
	data, err := json.Marshal(st)
	if err != nil {
		return err
	}
	if dir := filepath.Dir(path); dir != "" && dir != "." {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			return err
		}
	}
	tmp := path + ".tmp"
	f, err := os.OpenFile(tmp, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	if _, err := f.Write(data); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)
		return err
	}
	if err := f.Sync(); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)
		return err
	}
	if err := f.Close(); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return os.Rename(tmp, path)
}

func postTsubasaBatch(client *http.Client, reportURL string, headers map[string]string, batchID string, deltas []tsReportUser, onlineCount *int) bool {
	if deltas == nil {
		deltas = []tsReportUser{}
	}
	body := tsPostBody{
		BatchID:     batchID,
		Users:       deltas,
		OnlineCount: onlineCount,
	}
	payload, err := json.Marshal(body)
	if err != nil {
		return false
	}
	req, err := http.NewRequest(http.MethodPost, reportURL, bytes.NewReader(payload))
	if err != nil {
		return false
	}
	req.Header.Set("Content-Type", "application/json")
	for k, v := range headers {
		req.Header.Set(k, v)
	}
	resp, err := client.Do(req)
	if err != nil {
		return false
	}
	defer resp.Body.Close()
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 4096))
		return false
	}
	var ack tsPostAck
	if err := json.NewDecoder(io.LimitReader(resp.Body, 64*1024)).Decode(&ack); err != nil {
		return false
	}
	return ack.OK
}

func newBatchID() (string, error) {
	var b [16]byte
	if _, err := rand.Read(b[:]); err != nil {
		return "", err
	}
	return hex.EncodeToString(b[:]), nil
}

func runTsubasaReport(ctrlURL, stateFile, curlCfg string) error {
	getClient := &http.Client{Timeout: 5 * time.Second}
	postClient := &http.Client{Timeout: 15 * time.Second}
	return runTsubasaReportWithClients(ctrlURL, stateFile, curlCfg, getClient, postClient)
}

func runTsubasaReportWithClients(ctrlURL, stateFile, curlCfg string, getClient, postClient *http.Client) error {
	if strings.TrimSpace(ctrlURL) == "" || strings.TrimSpace(stateFile) == "" || strings.TrimSpace(curlCfg) == "" {
		return errors.New("ctrl-url, state-file, and curl-cfg are required")
	}
	reportURL, headers, err := parseCurlConfig(curlCfg)
	if err != nil {
		return err
	}

	st, migratedV2 := loadTsubasaState(stateFile)

	// Migrate oversized pending items or v2 state BEFORE sampling so we never skip a tick.
	if st.Pending != nil && st.Pending.BatchID != "" && st.Pending.Users != nil {
		oversized := false
		for _, x := range st.Pending.Users {
			if x.U > tsMaxChunkBytes || x.D > tsMaxChunkBytes {
				oversized = true
				break
			}
		}
		if oversized {
			for _, x := range st.Pending.Users {
				du := x.U
				if du < 0 {
					du = 0
				}
				dd := x.D
				if dd < 0 {
					dd = 0
				}
				addTsubasaBacklog(st.Backlog, x.UserID, du, dd)
			}
			st.Pending = nil
			_ = saveTsubasaState(stateFile, st)
		} else if migratedV2 {
			_ = saveTsubasaState(stateFile, st)
		}
	}

	// ALWAYS sample ctrlURL and fold newly accrued deltas into durable backlog (even while retrying pending).
	var onlineCount *int
	if resp, gerr := getClient.Get(ctrlURL); gerr == nil {
		if resp.StatusCode >= 200 && resp.StatusCode < 300 {
			var cur []tsCtrlUser
			if derr := json.NewDecoder(resp.Body).Decode(&cur); derr == nil && cur != nil {
				cnt := 0
				nextWM := make(map[string]tsWatermarkEntry, len(st.Watermark)+len(cur))
				for k, v := range st.Watermark {
					nextWM[k] = v
				}
				for _, item := range cur {
					if item.Sessions > 0 {
						cnt++
					}
					m := tsUserNameRe.FindStringSubmatch(item.Name)
					if m == nil {
						continue
					}
					uid, perr := strconv.ParseInt(m[1], 10, 64)
					if perr != nil || uid <= 0 {
						continue
					}
					bu := item.BytesFromClient
					if bu < 0 {
						bu = 0
					}
					bd := item.BytesToClient
					if bd < 0 {
						bd = 0
					}
					var baseU, baseD int64
					if prev, ok := st.Watermark[item.Name]; ok && prev.Since == item.Since && bu >= prev.U && bd >= prev.D {
						baseU = prev.U
						baseD = prev.D
					}
					addTsubasaBacklog(st.Backlog, uid, bu-baseU, bd-baseD)
					nextWM[item.Name] = tsWatermarkEntry{
						Since: item.Since,
						U:     bu,
						D:     bd,
					}
				}
				onlineCount = &cnt
				st.Watermark = nextWM
				_ = saveTsubasaState(stateFile, st)
			}
		}
		_ = resp.Body.Close()
	}

	// If an unconfirmed batch is already in flight, retry it with the exact same batch_id & users.
	if st.Pending != nil && st.Pending.BatchID != "" && len(st.Pending.Users) > 0 {
		if postTsubasaBatch(postClient, reportURL, headers, st.Pending.BatchID, st.Pending.Users, onlineCount) {
			st.Pending = nil
			_ = saveTsubasaState(stateFile, st)
		}
		return nil
	}

	// Slice at most tsMaxChunkBytes per user from backlog in ascending numeric user_id order.
	keys := make([]string, 0, len(st.Backlog))
	for k := range st.Backlog {
		keys = append(keys, k)
	}
	sort.Slice(keys, func(i, j int) bool {
		ni, ei := strconv.ParseInt(keys[i], 10, 64)
		nj, ej := strconv.ParseInt(keys[j], 10, 64)
		if ei == nil && ej == nil {
			return ni < nj
		}
		return keys[i] < keys[j]
	})

	deltas := make([]tsReportUser, 0, len(keys))
	for _, key := range keys {
		uid, perr := strconv.ParseInt(key, 10, 64)
		if perr != nil || uid <= 0 {
			delete(st.Backlog, key)
			continue
		}
		entry := st.Backlog[key]
		bu := entry.U
		if bu < 0 {
			bu = 0
		}
		bd := entry.D
		if bd < 0 {
			bd = 0
		}
		if bu == 0 && bd == 0 {
			delete(st.Backlog, key)
			continue
		}
		su := bu
		if su > tsMaxChunkBytes {
			su = tsMaxChunkBytes
		}
		sd := bd
		if sd > tsMaxChunkBytes {
			sd = tsMaxChunkBytes
		}
		remU := bu - su
		remD := bd - sd
		if remU > 0 || remD > 0 {
			st.Backlog[key] = tsBacklogEntry{U: remU, D: remD}
		} else {
			delete(st.Backlog, key)
		}
		deltas = append(deltas, tsReportUser{
			UserID: uid,
			U:      su,
			D:      sd,
		})
	}

	if len(deltas) == 0 {
		_ = saveTsubasaState(stateFile, st)
		if onlineCount != nil {
			_ = postTsubasaBatch(postClient, reportURL, headers, "", []tsReportUser{}, onlineCount)
		}
		return nil
	}

	bid, err := newBatchID()
	if err != nil {
		return err
	}
	st.Pending = &tsPendingBatch{
		BatchID: bid,
		Users:   deltas,
	}
	// Persist watermark + remaining backlog + pending chunk atomically BEFORE sending HTTP POST.
	if err := saveTsubasaState(stateFile, st); err != nil {
		return err
	}
	if postTsubasaBatch(postClient, reportURL, headers, bid, deltas, onlineCount) {
		st.Pending = nil
		_ = saveTsubasaState(stateFile, st)
	}
	return nil
}
