package singbox

import (
	"testing"

	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/kernel"
	"github.com/cedar2025/xboard-node/internal/model"
)

func TestBuildRoutes_GlobalLandingDoesNotShadowBlockOrSSRF(t *testing.T) {
	panelRoutes := []model.RouteRule{
		{ID: 5, Match: []string{"ping0.cc"}, Action: "block"},
		{ID: 9, Match: []string{"direct.example.com"}, Action: "direct"},
	}
	custom := []map[string]any{
		{"outbound": "landing_61"},
	}

	route := buildOrderedSingboxRoutes(panelRoutes, nil, custom)
	if route["final"] != "landing_61" {
		t.Fatalf("expected final=landing_61, got %v", route["final"])
	}
	rules := route["rules"].([]M)
	if len(rules) != 4 {
		t.Fatalf("expected 4 rules (2 ssrf + 1 block + 1 direct), got %d: %v", len(rules), rules)
	}
	if rules[0]["outbound"] != "block" || rules[1]["outbound"] != "block" {
		t.Fatalf("expected SSRF block rules first, got %v / %v", rules[0], rules[1])
	}
	if rules[2]["outbound"] != "block" {
		t.Fatalf("expected ping0.cc block rule before direct/final, got %v", rules[2])
	}
	if ds, ok := rules[2]["domain_suffix"].([]string); !ok || len(ds) != 1 || ds[0] != "ping0.cc" {
		t.Fatalf("unexpected ping0 rule matcher: %v", rules[2])
	}
	if rules[3]["outbound"] != "direct" {
		t.Fatalf("expected direct route after block, got %v", rules[3])
	}
}

func TestBuildRoutes_DomainLandingAndGlobalLandingRespectBlockPrecedence(t *testing.T) {
	panelRoutes := []model.RouteRule{
		{ID: 5, Match: []string{"ping0.cc"}, Action: "block"},
	}
	custom := []map[string]any{
		{"outbound": "landing_21", "domain_suffix": []string{"instagram.com"}},
		{"outbound": "landing_58"},
	}

	route := buildOrderedSingboxRoutes(panelRoutes, nil, custom)
	if route["final"] != "landing_58" {
		t.Fatalf("expected final=landing_58, got %v", route["final"])
	}
	rules := route["rules"].([]M)
	if len(rules) != 4 {
		t.Fatalf("expected 4 rules (block + domain landing + 2 ssrf), got %d: %v", len(rules), rules)
	}
	if rules[0]["outbound"] != "block" {
		t.Fatalf("expected panel block before domain landing, got %v", rules[0])
	}
	if rules[1]["outbound"] != "landing_21" {
		t.Fatalf("expected domain landing second, got %v", rules[1])
	}
	if rules[2]["outbound"] != "block" || rules[3]["outbound"] != "block" {
		t.Fatalf("expected SSRF block rules before final global landing, got %v / %v", rules[2], rules[3])
	}
}

func TestBuildConfig_InjectsSniffWhenRoutesPresent(t *testing.T) {
	nc := &model.NodeSpec{
		Protocol:     "socks",
		Routes:       []model.RouteRule{{ID: 5, Match: []string{"ping0.cc"}, Action: "block"}},
		CustomRoutes: []map[string]any{{"outbound": "landing_61"}},
	}
	cfg := buildConfig(config.KernelConfig{Type: "singbox"}, nc, nil, kernel.TLSCert{})
	rules := cfg["route"].(M)["rules"].([]M)
	if len(rules) == 0 || rules[0]["action"] != "sniff" {
		t.Fatalf("expected first rule to be sniff action, got %v", rules)
	}
	if cfg["route"].(M)["final"] != "landing_61" {
		t.Fatalf("expected final=landing_61, got %v", cfg["route"].(M)["final"])
	}
}
