import importlib.util
import json
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location('route_precedence_patch', HERE / 'route-precedence-patch.py')
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)


class RoutePrecedencePatchTest(unittest.TestCase):
    def _seed(self, root: Path) -> None:
        (root / 'internal/kernel/singbox').mkdir(parents=True)
        (root / 'internal/kernel/xray').mkdir(parents=True)
        (root / 'build-source.json').write_text(json.dumps({
            'upstream_commit': '0a29338e1f102a462363ce3527417029f89bab28',
            'features': ['onenew-panel-egress-v1'],
        }), encoding='utf-8')
        (root / 'internal/kernel/singbox/config.go').write_text(
            'package singbox\n'
            'func buildConfig() M {\n'
            '\tapplyMachineIPFamily(cfg, model.PanelIPFamily(kcfg, nc))\n'
            '\treturn cfg\n'
            '}\n'
            'func buildRoutes(panelRoutes []model.RouteRule, customRules []model.CustomRouteRule, custom []map[string]any) M {\n'
            '\treturn M{"final": "direct", "rules": []M{{}}}\n'
            '}\n',
            encoding='utf-8',
        )
        (root / 'internal/kernel/xray/config.go').write_text(
            'package xray\n'
            'func buildConfig() M {\n'
            '\tcfg["routing"] = buildRouting(nc.Routes, nc.CustomRouteRules, mergeRouteList(nc.CustomRoutes, kcfg.CustomRoute))\n'
            '\treturn cfg\n'
            '}\n'
            'func buildRouting(rules []model.RouteRule, customRouteRules []model.CustomRouteRule, customRules []map[string]any) M {\n'
            '\treturn M{"domainStrategy": "AsIs", "rules": []M{{}}}\n'
            '}\n',
            encoding='utf-8',
        )

    def test_apply_is_idempotent_and_wires_helpers(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            self._seed(root)
            mod.apply(root)
            mod.apply(root)

            sb = (root / 'internal/kernel/singbox/config.go').read_text(encoding='utf-8')
            self.assertIn('return buildOrderedSingboxRoutes(panelRoutes, customRules, custom)', sb)
            self.assertIn('ensureSingboxSniffRule(cfg, nc)', sb)
            self.assertTrue((root / 'internal/kernel/singbox/onenew_route_precedence.go').is_file())
            self.assertTrue((root / 'internal/kernel/singbox/onenew_route_precedence_test.go').is_file())

            xr = (root / 'internal/kernel/xray/config.go').read_text(encoding='utf-8')
            self.assertIn('return buildOrderedXrayRouting(rules, customRouteRules, customRules)', xr)
            self.assertIn('ensureXraySniffing(cfg, nc)', xr)
            self.assertTrue((root / 'internal/kernel/xray/onenew_route_precedence.go').is_file())
            self.assertTrue((root / 'internal/kernel/xray/onenew_route_precedence_test.go').is_file())

            manifest = json.loads((root / 'build-source.json').read_text(encoding='utf-8'))
            self.assertIn('onenew-route-precedence-v1', manifest['features'])
            self.assertEqual(manifest['features'].count('onenew-route-precedence-v1'), 1)

    def test_rejects_wrong_commit(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            self._seed(root)
            (root / 'build-source.json').write_text(json.dumps({
                'upstream_commit': 'wrong',
                'features': ['onenew-panel-egress-v1'],
            }), encoding='utf-8')
            with self.assertRaisesRegex(ValueError, 'pinned'):
                mod.apply(root)


if __name__ == '__main__':
    unittest.main()
