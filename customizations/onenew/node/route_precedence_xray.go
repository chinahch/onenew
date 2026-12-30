package xray

import (
	"strings"

	"github.com/cedar2025/xboard-node/internal/model"
)

func isCatchAllXrayCustomRule(cr map[string]any) bool {
	if len(cr) == 0 {
		return false
	}
	hasTarget := false
	if out, ok := cr["outboundTag"].(string); ok && strings.TrimSpace(out) != "" {
		hasTarget = true
	}
	if bal, ok := cr["balancerTag"].(string); ok && strings.TrimSpace(bal) != "" {
		hasTarget = true
	}
	if !hasTarget {
		return false
	}
	for k, v := range cr {
		switch k {
		case "type", "outboundTag", "balancerTag":
		case "network":
			s, ok := v.(string)
			if !ok {
				return false
			}
			norm := strings.ToLower(strings.ReplaceAll(strings.TrimSpace(s), " ", ""))
			if norm != "tcp,udp" && norm != "udp,tcp" {
				return false
			}
		default:
			return false
		}
	}
	return true
}

func isPanelBlockRule(rule model.RouteRule) bool {
	return rule.Action != "direct" && rule.Action != "proxy"
}

func buildOrderedXrayRouting(rules []model.RouteRule, customRouteRules []model.CustomRouteRule, customRules []map[string]any) M {
	var specificCustom, catchAllCustom []map[string]any
	for _, cr := range customRules {
		if isCatchAllXrayCustomRule(cr) {
			catchAllCustom = append(catchAllCustom, cr)
			continue
		}
		specificCustom = append(specificCustom, cr)
	}

	var panelBlock, panelOther []model.RouteRule
	for _, r := range rules {
		if isPanelBlockRule(r) {
			panelBlock = append(panelBlock, r)
		} else {
			panelOther = append(panelOther, r)
		}
	}

	ssrfRule := M{
		"type": "field",
		"ip": []string{
			"10.0.0.0/8",
			"100.64.0.0/10",
			"127.0.0.0/8",
			"169.254.0.0/16",
			"172.16.0.0/12",
			"192.0.0.0/24",
			"192.168.0.0/16",
			"198.18.0.0/15",
			"fc00::/7",
			"fe80::/10",
			"::1/128",
		},
		"outboundTag": "block",
	}

	var xrayRules []M
	if len(customRouteRules) == 0 && len(specificCustom) == 0 {
		xrayRules = append(xrayRules, ssrfRule)
		for _, rule := range panelBlock {
			xrayRules = append(xrayRules, compilePanelRouteRule(rule)...)
		}
		for _, rule := range panelOther {
			xrayRules = append(xrayRules, compilePanelRouteRule(rule)...)
		}
		for _, cr := range catchAllCustom {
			xrayRules = append(xrayRules, M(cr))
		}
	} else {
		for _, rule := range panelBlock {
			xrayRules = append(xrayRules, compilePanelRouteRule(rule)...)
		}
		for _, rule := range customRouteRules {
			if rule.Disabled {
				continue
			}
			xrayRules = append(xrayRules, compileCustomRouteRule(rule)...)
		}
		for _, cr := range specificCustom {
			xrayRules = append(xrayRules, M(cr))
		}
		xrayRules = append(xrayRules, ssrfRule)
		for _, rule := range panelOther {
			xrayRules = append(xrayRules, compilePanelRouteRule(rule)...)
		}
		for _, cr := range catchAllCustom {
			xrayRules = append(xrayRules, M(cr))
		}
	}

	return M{
		"domainStrategy": "AsIs",
		"rules":          xrayRules,
	}
}

func ensureXraySniffing(cfg M, nc *model.NodeSpec) {
	if nc == nil || (len(nc.Routes) == 0 && len(nc.CustomRoutes) == 0 && len(nc.CustomRouteRules) == 0) {
		return
	}
	inbounds, ok := cfg["inbounds"].([]M)
	if !ok {
		return
	}
	for _, ib := range inbounds {
		if _, exists := ib["sniffing"]; !exists {
			ib["sniffing"] = M{
				"enabled":      true,
				"destOverride": []string{"http", "tls", "quic"},
				"routeOnly":    true,
			}
		}
	}
}
