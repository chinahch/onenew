package panel

import (
	"context"
	"errors"
)

type LiveBandwidthNode struct {
	NodeID int                 `json:"node_id"`
	Users  map[string][2]int64 `json:"users"`
}

type LiveBandwidthPayload struct {
	MachineID   int                 `json:"machine_id"`
	IntervalSec int                 `json:"interval_sec"`
	Nodes       []LiveBandwidthNode `json:"nodes"`
}

func (c *Client) SendLiveBandwidth(ctx context.Context, payload LiveBandwidthPayload) error {
	payload.MachineID = c.machineID
	resp, err := c.probeRequest(ctx, "POST", "/api/v3/server/live-bandwidth", payload)
	if err != nil {
		return errors.New("live bandwidth delivery unavailable")
	}
	defer resp.Body.Close()
	return nil
}
