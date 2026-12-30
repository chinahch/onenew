"""Ensure SSRF and panel block route groups precede global catch-all landing rules."""
import argparse
import hashlib
import json
import shutil
from pathlib import Path

HERE = Path(__file__).resolve().parent
FEATURE = 'onenew-route-precedence-v1'


def replace_func_body(text: str, sig: str, body: str, label: str) -> str:
    idx = text.find(sig)
    if idx == -1:
        raise ValueError(f'Anchor not found for {label}: {sig}')
    if text.count(sig) != 1:
        raise ValueError(f'Expected single anchor for {label}')
    brace_start = text.index('{', idx + len(sig) - 1)
    depth = 0
    end = -1
    for i in range(brace_start, len(text)):
        ch = text[i]
        if ch == '{':
            depth += 1
        elif ch == '}':
            depth -= 1
            if depth == 0:
                end = i
                break
    if end == -1:
        raise ValueError(f'Unclosed function body for {label}')
    return text[:brace_start + 1] + '\n' + body + '\n' + text[end:]


def replace_once(path: Path, old: str, new: str, label: str) -> None:
    text = path.read_text(encoding='utf-8')
    if new in text:
        return
    if text.count(old) != 1:
        raise ValueError(f'Anchor changed for {label}: {path}')
    path.write_text(text.replace(old, new, 1), encoding='utf-8', newline='\n')


def apply(source: Path) -> None:
    source = Path(source).resolve()
    manifest_path = source / 'build-source.json'
    manifest = json.loads(manifest_path.read_text(encoding='utf-8'))
    if manifest.get('upstream_commit') != '0a29338e1f102a462363ce3527417029f89bab28':
        raise ValueError('Requires pinned Onenew native source')
    if 'onenew-panel-egress-v1' not in manifest.get('features', []):
        raise ValueError('Apply egress-patch.py before route-precedence-patch.py')

    # Patch sing-box config.go
    sb_path = source / 'internal/kernel/singbox/config.go'
    sb_text = sb_path.read_text(encoding='utf-8')
    sb_sig = 'func buildRoutes(panelRoutes []model.RouteRule, customRules []model.CustomRouteRule, custom []map[string]any) M {'
    sb_body = '\treturn buildOrderedSingboxRoutes(panelRoutes, customRules, custom)'
    if sb_body not in sb_text:
        sb_text = replace_func_body(sb_text, sb_sig, sb_body, 'singbox buildRoutes')
        sb_path.write_text(sb_text, encoding='utf-8', newline='\n')
    replace_once(
        sb_path,
        '\tapplyMachineIPFamily(cfg, model.PanelIPFamily(kcfg, nc))\n\treturn cfg',
        '\tapplyMachineIPFamily(cfg, model.PanelIPFamily(kcfg, nc))\n\tensureSingboxSniffRule(cfg, nc)\n\treturn cfg',
        'singbox ensureSingboxSniffRule',
    )

    # Patch xray config.go
    xr_path = source / 'internal/kernel/xray/config.go'
    xr_text = xr_path.read_text(encoding='utf-8')
    xr_sig = 'func buildRouting(rules []model.RouteRule, customRouteRules []model.CustomRouteRule, customRules []map[string]any) M {'
    xr_body = '\treturn buildOrderedXrayRouting(rules, customRouteRules, customRules)'
    if xr_body not in xr_text:
        xr_text = replace_func_body(xr_text, xr_sig, xr_body, 'xray buildRouting')
        xr_path.write_text(xr_text, encoding='utf-8', newline='\n')
    replace_once(
        xr_path,
        '\tcfg["routing"] = buildRouting(nc.Routes, nc.CustomRouteRules, mergeRouteList(nc.CustomRoutes, kcfg.CustomRoute))',
        '\tcfg["routing"] = buildRouting(nc.Routes, nc.CustomRouteRules, mergeRouteList(nc.CustomRoutes, kcfg.CustomRoute))\n\tensureXraySniffing(cfg, nc)',
        'xray ensureXraySniffing',
    )

    # Copy Go helpers and tests
    for name in ['route_precedence_singbox.go', 'route_precedence_singbox_test.go']:
        target_name = 'onenew_route_precedence_test.go' if name.endswith('_test.go') else 'onenew_route_precedence.go'
        shutil.copyfile(HERE / name, source / 'internal/kernel/singbox' / target_name)
    for name in ['route_precedence_xray.go', 'route_precedence_xray_test.go']:
        target_name = 'onenew_route_precedence_test.go' if name.endswith('_test.go') else 'onenew_route_precedence.go'
        shutil.copyfile(HERE / name, source / 'internal/kernel/xray' / target_name)

    features = manifest.setdefault('features', [])
    if FEATURE not in features:
        features.append(FEATURE)
    manifest['onenew_route_precedence_sha256'] = {
        name: hashlib.sha256((HERE / name).read_bytes()).hexdigest()
        for name in [
            'route-precedence-patch.py',
            'route_precedence_singbox.go',
            'route_precedence_singbox_test.go',
            'route_precedence_xray.go',
            'route_precedence_xray_test.go',
        ]
    }
    manifest_path.write_text(json.dumps(manifest, indent=2) + '\n', encoding='utf-8')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', type=Path, required=True)
    apply(parser.parse_args().source)
