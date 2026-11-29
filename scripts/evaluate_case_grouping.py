"""Compare the frozen baseline and revised pipeline using existing private artifacts.
Run with the analysis venv from repository root. No training or DB writes.
"""
from __future__ import annotations
import argparse
import csv
import hashlib
import json
import subprocess
import sys
import time
import types
from collections import Counter
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASE = "967f29db79717c71c2cdcef80985758b3a180729"
sys.path.insert(0, str(ROOT / "services/analysis"))


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--dataset', type=Path, required=True)
    p.add_argument('--app', required=True)
    p.add_argument('--output', type=Path, required=True, help='New directory, outside model artifact storage')
    p.add_argument('--php', default='php')
    args = p.parse_args()
    if args.output.exists():
        p.error('Output directory already exists; use a new directory.')
    from uc01 import pipeline
    from uc01.schemas import AnalyzeRequest
    expected = json.loads((ROOT / 'docs/evidence/uc01_artifact_hashes.json').read_text(encoding='utf-8'))['sha256']
    actual = {name: sha(pipeline.ARTIFACT_DIR / name) for name in ('sentiment_pipeline.joblib', 'slang_map.json', 'domain_rules.json')}
    actual['maintain_gov_preprocess.py'] = sha(Path(pipeline.__file__).with_name('maintain_gov_preprocess.py'))
    # Windows autocrlf can change source bytes; accept LF-normalized source hash.
    if actual['maintain_gov_preprocess.py'] != expected['maintain_gov_preprocess.py']:
        actual['maintain_gov_preprocess.py'] = hashlib.sha256(Path(pipeline.__file__).with_name('maintain_gov_preprocess.py').read_bytes().replace(b'\r\n', b'\n')).hexdigest()
    if any(actual[k] != expected[k] for k in actual):
        raise SystemExit('Private artifacts or preprocessing hash differs from the frozen baseline. Do not substitute CI fixtures; verify original files.')
    # Invoke the real PHP importer; no database operations or fabricated columns.
    php = r'''require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo json_encode((new \App\Services\FeedbackCsv)->parse($argv[1]), JSON_THROW_ON_ERROR);'''
    rows = json.loads(subprocess.check_output([args.php, '-r', php, str(args.dataset.resolve())], cwd=ROOT / 'apps/api', text=True, encoding='utf-8'))
    request = AnalyzeRequest(batch_id=1, reviews=[{'review_id': i+1, 'text': row['teks_ulasan']} for i, row in enumerate(rows)])
    source = subprocess.check_output(['git','show',BASE+':services/analysis/uc01/pipeline.py'], cwd=ROOT, text=True, encoding='utf-8')
    legacy = types.ModuleType('uc01.frozen_baseline')
    legacy.__file__ = pipeline.__file__
    legacy.__package__ = 'uc01'
    exec(compile(source, '<frozen baseline '+BASE+'>', 'exec'), legacy.__dict__)
    # Warm up model loading so elapsed times reflect analysis, not disk I/O.
    pipeline.load_resources(); legacy.load_resources()
    results = []
    outputs = []
    for label, module in [('baseline', legacy), ('revised', pipeline)]:
        start = time.perf_counter(); out = module.analyze(request); seconds = time.perf_counter()-start
        ids = [str(i) for c in out.cases for i in c.member_review_ids]
        assert len(ids) == len(set(ids))
        assert len(out.results) == len(rows)
        assert set(str(r.review_id) for r in out.results) == set(str(r.review_id) for r in request.reviews)
        candidate = {str(r.review_id) for r in out.results if r.disposition == 'candidate_issue'}
        assert set(ids) == candidate
        assert all(c.frequency == len(c.member_review_ids) for c in out.cases)
        results.append({'method':label, 'reviews':len(rows),'candidate_reviews':len(ids),'cases':len(out.cases),'analysis_seconds':round(seconds,4), 'analysis_version':out.analysis_version})
        outputs.append(out)
    stable = lambda o: {str(r.review_id):(r.sentiment,r.category,r.severity,r.issue,r.module,r.feature,r.disposition) for r in o.results}
    assert stable(outputs[0]) == stable(outputs[1]), 'Non-grouping inference unexpectedly changed'
    assert {str(i) for c in outputs[0].cases for i in c.member_review_ids} == {str(i) for c in outputs[1].cases for i in c.member_review_ids}
    before, after = results
    reduction = 100*(before['cases']-after['cases'])/before['cases'] if before['cases'] else None
    args.output.mkdir(parents=True, exist_ok=False)
    report = {'app':args.app,'dataset_sha256':sha(args.dataset),'baseline_commit':BASE,'revision_commit':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(), 'comparison':results,'case_reduction_percent':reduction,'feedback_retention_percent':100,'non_grouping_inference_unchanged':True,'human_grouping_correctness_evaluated':False,'end_to_end_tested':False,'artifact_sha256':actual,'notes':'Real dataset provenance must be recorded separately. Timing excludes upload, DB and queue. Review retention here is inference coverage, not database verification.'}
    (args.output/'grouping_metrics.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
    (args.output/'artifact_verification.json').write_text(json.dumps({'verified':True,'expected':expected,'actual':actual},indent=2)+'\n',encoding='utf-8')
    with (args.output/'grouping_comparison.csv').open('w',newline='',encoding='utf-8') as f:
        writer=csv.DictWriter(f,fieldnames=list(before));writer.writeheader();writer.writerows(results)
    print(json.dumps(report,indent=2))

if __name__ == '__main__':
    main()
