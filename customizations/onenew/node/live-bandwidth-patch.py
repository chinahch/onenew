"""Add 5-second real-time per-user bandwidth telemetry to pinned node source."""
import argparse
import json
import shutil
from pathlib import Path

HERE = Path(__file__).resolve().parent


def patch(source):
    source = Path(source)

    def edit(name, old, new):
        p = source / name
        s = p.read_text(encoding='utf-8')
        if new in s or ''.join(new.split()) in ''.join(s.split()):
            return
        if old not in s:
            raise ValueError(f'live bandwidth anchor changed: {name} {old[:70]}')
        p.write_text(s.replace(old, new, 1), encoding='utf-8', newline='\n')

    overlay = HERE / 'live-bandwidth-overlay'
    for p in overlay.rglob('*'):
        if p.is_file():
            dest = source / p.relative_to(overlay)
            dest.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(p, dest)

    edit(
        'internal/machine/machine.go',
        'o.runCtx = ctx',
        'o.runCtx = ctx\n\tliveBwCtx, stopLiveBw := context.WithCancel(ctx)\n\tdefer stopLiveBw()\n\tgo o.runLiveBandwidth(liveBwCtx)',
    )

    if (source / 'internal/machine/caddy_enrollment_test.go').exists():
        edit(
            'internal/machine/caddy_enrollment_test.go',
            'if r.URL.Path == "/api/v3/server/probes" {',
            '''if r.URL.Path == "/api/v3/server/live-bandwidth" {
\t\t\t\tw.Header().Set("Content-Type", "application/json")
\t\t\t\tfmt.Fprint(w, `{"accepted":true}`)
\t\t\t\treturn
\t\t\t}
\t\t\tif r.URL.Path == "/api/v3/server/probes" {''',
        )

    manifest = source / 'build-source.json'
    data = json.loads(manifest.read_text(encoding='utf-8'))
    data['features'] = sorted(set(data.get('features', []) + ['onenew-live-bandwidth-v1']))
    manifest.write_text(json.dumps(data, indent=2) + '\n', encoding='utf-8')


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--source', type=Path, required=True)
    patch(parser.parse_args().source.resolve())
