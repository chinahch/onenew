package machine

import (
	"context"
	"sort"
	"strconv"
	"time"

	"github.com/cedar2025/xboard-node/internal/panel"
	"github.com/cedar2025/xboard-node/internal/service"
)

const (
	liveBandwidthInterval    = 5 * time.Second
	liveBandwidthMinBps      = 8000 // 1 KB/s (8 Kbps) noise floor
	liveBandwidthMaxPerNode  = 20
)

type liveBwEntry struct {
	uid   int
	upBps int64
	dnBps int64
}

func (o *Orchestrator) runLiveBandwidth(ctx context.Context) {
	ticker := time.NewTicker(liveBandwidthInterval)
	defer ticker.Stop()

	prev := make(map[int]map[int][2]int64)
	prevAt := make(map[int]time.Time)
	hadActive := false

	for {
		select {
		case <-ctx.Done():
			return
		case now := <-ticker.C:
			o.mu.Lock()
			snapshot := make(map[int]*service.Service, len(o.nodes))
			for id, h := range o.nodes {
				if h != nil && h.service != nil {
					snapshot[id] = h.service
				}
			}
			o.mu.Unlock()

			// Prune stopped nodes from baseline maps.
			for id := range prev {
				if _, ok := snapshot[id]; !ok {
					delete(prev, id)
					delete(prevAt, id)
				}
			}

			var nodes []panel.LiveBandwidthNode
			totalActive := 0

			for nodeID, svc := range snapshot {
				cur := svc.LiveUserTraffic(ctx)
				if cur == nil {
					continue
				}
				lastMap, hasPrev := prev[nodeID]
				lastTime := prevAt[nodeID]
				prev[nodeID] = cur
				prevAt[nodeID] = now

				if !hasPrev || lastTime.IsZero() {
					continue
				}
				dt := now.Sub(lastTime).Seconds()
				if dt < 1.0 || dt > 60.0 {
					continue
				}

				var entries []liveBwEntry
				for uid, pair := range cur {
					if uid <= 0 {
						continue
					}
					lastPair := lastMap[uid]
					du := pair[0] - lastPair[0]
					dd := pair[1] - lastPair[1]
					if du < 0 {
						du = 0
					}
					if dd < 0 {
						dd = 0
					}
					upBps := int64(float64(du*8) / dt)
					dnBps := int64(float64(dd*8) / dt)
					if upBps+dnBps >= liveBandwidthMinBps {
						entries = append(entries, liveBwEntry{uid: uid, upBps: upBps, dnBps: dnBps})
					}
				}

				if len(entries) > 0 {
					sort.Slice(entries, func(i, j int) bool {
						ti := entries[i].upBps + entries[i].dnBps
						tj := entries[j].upBps + entries[j].dnBps
						if ti != tj {
							return ti > tj
						}
						return entries[i].uid < entries[j].uid
					})
					if len(entries) > liveBandwidthMaxPerNode {
						entries = entries[:liveBandwidthMaxPerNode]
					}
					users := make(map[string][2]int64, len(entries))
					for _, e := range entries {
						users[strconv.Itoa(e.uid)] = [2]int64{e.upBps, e.dnBps}
					}
					nodes = append(nodes, panel.LiveBandwidthNode{
						NodeID: nodeID,
						Users:  users,
					})
					totalActive += len(entries)
				} else if hadActive {
					// Send empty map once so panel clears stale speed immediately.
					nodes = append(nodes, panel.LiveBandwidthNode{
						NodeID: nodeID,
						Users:  map[string][2]int64{},
					})
				}
			}

			if totalActive > 0 || hadActive {
				sendCtx, cancel := context.WithTimeout(ctx, 4*time.Second)
				_ = o.client.SendLiveBandwidth(sendCtx, panel.LiveBandwidthPayload{
					IntervalSec: int(liveBandwidthInterval / time.Second),
					Nodes:       nodes,
				})
				cancel()
				hadActive = totalActive > 0
			}
		}
	}
}
