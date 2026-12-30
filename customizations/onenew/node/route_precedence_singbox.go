package singbox

import (
	"strings"

	"github.com/cedar2025/xboard-node/internal/model"
)

func isCatchAllSingboxCustomRule(cr map[string]any) (string, bool) {
	if len(cr) == 0 {
		return "", false
	}
	outbound, ok := cr["outbound"].(string)
	if !ok || strings.TrimSpace(outbound) == "" {
		return "", false
	}
	for k := range cr {
		if k != "outbound" && k != "action" {
			return "", false
		}
	}
	if action, hasAction := cr["action"]; hasAction {
		if s, ok := action.(string); !ok || (s != "" && s != "route") {
			return "", false
		}
	}
	return strings.TrimSpace(outbound), true
}

func isPanelBlockRule(pr model.RouteRule) bool {
	return pr.Action != "direct" && pr.Action != "dns" && pr.Action != "proxy"
}

func buildOrderedSingboxRoutes(panelRoutes []model.RouteRule, customRules []model.CustomRouteRule, custom []map[string]any) M {
	var specificCustom []map[string]any
	var trailingCatchAll []M
	catchAllOutbound := ""

	for _, cr := range custom {
		if out, ok := isCatchAllSingboxCustomRule(cr); ok {
			if catchAllOutbound == "" {
				catchAllOutbound = out
			} else {
				trailingCatchAll = append(trailingCatchAll, M(cr))
			}
			continue
		}
		specificCustom = append(specificCustom, cr)
	}

	var panelBlock, panelOther []model.RouteRule
	for _, pr := range panelRoutes {
		if isPanelBlockRule(pr) {
			panelBlock = append(panelBlock, pr)
		} else {
			panelOther = append(panelOther, pr)
		}
	}

	ssrfRules := []M{
		{
			"outbound": "block",
			"ip_cidr": []string{
				"10.0.0.0/8",
				"100.64.0.0/10",
				"127.0.0.0/8",
				"169.254.0.0/16",
				"172.16.0.0/12",
				"192.0.0.0/24",
				"192.168.0.0/16",
				"198.18.0.0/15",
			},
		},
		{
			"outbound": "block",
			"ip_cidr": []string{
				"fc00::/7",
				"fe80::/10",
				"::1/128",
			},
		},
	}

	var rules []M
	if len(customRules) == 0 && len(specificCustom) == 0 {
		rules = append(rules, ssrfRules...)
		for _, pr := range panelBlock {
			rules = append(rules, compilePanelRouteRule(pr)...)
		}
		for _, pr := range panelOther {
			rules = append(rules, compilePanelRouteRule(pr)...)
		}
		rules = append(rules, trailingCatchAll...)
	} else {
		for _, pr := range panelBlock {
			rules = append(rules, compilePanelRouteRule(pr)...)
		}
		for _, rule := range customRules {
			if rule.Disabled {
				continue
			}
			rules = append(rules, compileCustomRouteRule(rule)...)
		}
		for _, cr := range specificCustom {
			rules = append(rules, M(cr))
		}
		rules = append(rules, ssrfRules...)
		for _, pr := range panelOther {
			rules = append(rules, compilePanelRouteRule(pr)...)
		}
		rules = append(rules, trailingCatchAll...)
	}

	finalOut := "direct"
	if catchAllOutbound != "" {
		finalOut = catchAllOutbound
	}

	return M{
		"final": finalOut,
		"rules": rules,
	}
}

func ensureSingboxSniffRule(cfg M, nc *model.NodeSpec) {
	if nc == nil || (len(nc.Routes) == 0 && len(nc.CustomRoutes) == 0 && len(nc.CustomRouteRules) == 0) {
		return
	}
	route, ok := cfg["route"].(M)
	if !ok {
		return
	}
	existing, _ := route["rules"].([]M)
	for _, r := range existing {
		if r["action"] == "sniff" {
			return
		}
	}
	next := make([]M, 0, len(existing)+1)
	next = append(next, M{"action": "sniff"})
	next = append(next, existing...)
	route["rules"] = next
}
