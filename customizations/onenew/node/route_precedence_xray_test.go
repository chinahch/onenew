package xray

import (
	"testing"

	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/kernel"
	"github.com/cedar2025/xboard-node/internal/model"
)

func TestBuildRouting_GlobalLandingDoesNotShadowBlockOrSSRF(t *testing.T) {
	panelRoutes := []model.RouteRule{
		{ID: 5, Match: []string{"ping0.cc"}, Action: "block"},
	}
	custom := []map[string]any{
		{"type": "field", "outboundTag": "landing_61", "network": "tcp,udp"},
	}

	routing := buildOrderedXrayRouting(panelRoutes, nil, custom)
	rules := routing["rules"].([]M)
	if len(rules) != 3 {
		t.Fatalf("expected 3 rules (ssrf + ping0 block + global landing), got %d: %v", len(rules), rules)
	}
	if rules[0]["outboundTag"] != "block" || rules[0]["ip"] == nil {
		t.Fatalf("expected SSRF block rule first, got %v", rules[0])
	}
	if rules[1]["outboundTag"] != "block" {
		t.Fatalf("expected ping0.cc block rule second, got %v", rules[1])
	}
	if rules[2]["outboundTag"] != "landing_61" {
		t.Fatalf("expected catch-all global landing last, got %v", rules[2])
	}
}

func TestBuildRouting_DomainLandingAndGlobalLandingRespectBlockPrecedence(t *testing.T) {
	panelRoutes := []model.RouteRule{
		{ID: 5, Match: []string{"ping0.cc"}, Action: "block"},
	}
	custom := []map[string]any{
		{"type": "field", "outboundTag": "landing_21", "domain": []string{"domain:instagram.com"}},
		{"type": "field", "outboundTag": "landing_58", "network": "tcp,udp"},
	}

	routing := buildOrderedXrayRouting(panelRoutes, nil, custom)
	rules := routing["rules"].([]M)
	if len(rules) != 4 {
		t.Fatalf("expected 4 rules (ping0 block + domain landing + ssrf + global landing), got %d: %v", len(rules), rules)
	}
	if rules[0]["outboundTag"] != "block" || rules[0]["domain"] == nil {
		t.Fatalf("expected panel block rule first, got %v", rules[0])
	}
	if rules[1]["outboundTag"] != "landing_21" {
		t.Fatalf("expected domain landing second, got %v", rules[1])
	}
	if rules[2]["outboundTag"] != "block" || rules[2]["ip"] == nil {
		t.Fatalf("expected SSRF block rule third, got %v", rules[2])
	}
	if rules[3]["outboundTag"] != "landing_58" {
		t.Fatalf("expected catch-all global landing last, got %v", rules[3])
	}
}

func TestBuildConfig_InjectsRouteOnlySniffingWhenRoutesPresent(t *testing.T) {
	nc := &model.NodeSpec{
		Protocol:     "vless",
		ServerPort:   25000,
		Routes:       []model.RouteRule{{ID: 5, Match: []string{"ping0.cc"}, Action: "block"}},
		CustomRoutes: []map[string]any{{"type": "field", "outboundTag": "landing_61", "network": "tcp,udp"}},
	}
	cfg := buildConfig(config.KernelConfig{Type: "xray", LogLevel: "error"}, nc, nil, kernel.TLSCert{})
	inbounds := cfg["inbounds"].([]M)
	sniff, ok := inbounds[0]["sniffing"].(M)
	if !ok || sniff["enabled"] != true || sniff["routeOnly"] != true {
		t.Fatalf("expected routeOnly sniffing on inbound, got %v", inbounds[0]["sniffing"])
	}
	rules := cfg["routing"].(M)["rules"].([]M)
	if rules[len(rules)-1]["outboundTag"] != "landing_61" {
		t.Fatalf("expected catch-all global landing last, got %v", rules)
	}
}
