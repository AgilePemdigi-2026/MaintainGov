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
    p.add_argument('--candidate-rules', type=Path)
    p.add_argument(
        '--grouping-mode',
        choices=['context', 'lexical', 'semantic'],
        default='context'
    )

    p.add_argument(
        '--similarity-threshold',
        type=float,
        default=0.60
    )

    p.add_argument(
        '--export-review-evidence',
        action='store_true',
        help='Export private review-level evaluation evidence'
    )

    args = p.parse_args()

    if args.export_review_evidence:
        private_root = (ROOT / 'tmp').resolve()

        if not args.output.resolve().is_relative_to(private_root):
            p.error('Review evidence must be stored under tmp/')

        if not args.candidate_rules:
            p.error('Review evidence requires candidate taxonomy')

    if not 0 < args.similarity_threshold <= 1:
        p.error('Invalid similarity threshold')

    if args.grouping_mode in ('lexical', 'semantic') and not args.candidate_rules:
        p.error('Grouping experiment requires candidate rules')

    if args.candidate_rules and not args.candidate_rules.is_file():
        p.error(f'Candidate rules not found: {args.candidate_rules}')

    if not args.dataset.is_file():
        p.error(f"Dataset not found: {args.dataset.resolve()}")

    if args.dataset.suffix.lower() != ".csv":
        p.error("Dataset must be a CSV file.")

    if args.dataset.stat().st_size == 0:
        p.error("Dataset file is empty.")

    if args.dataset.stat().st_size > 10_000_000:
        p.error("Dataset exceeds the 10 MB upload limit.")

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
    taxonomy_candidate = None

    if args.candidate_rules:
        candidate_rules = json.loads(
            args.candidate_rules.read_text(encoding='utf-8')
        )

        candidate_signature = hashlib.sha256(
            json.dumps(candidate_rules, sort_keys=True).encode()
        ).hexdigest()[:12]

        original_loader = pipeline.load_resources
        original_grouping = pipeline.group_issue_reviews
        original_grouping_version = pipeline.GROUPING_VERSION

        model, slang, _, _ = original_loader()

        e2_reference = None

        def candidate_loader():
            return model, slang, candidate_rules, candidate_signature

        try:
            pipeline.load_resources = candidate_loader

            if args.grouping_mode == 'lexical':

                from uc01.grouping import (
                    group_issue_reviews_lexical,
                    LEXICAL_VERSION
                )

                e2_reference = pipeline.analyze(request)

                pipeline.group_issue_reviews = (
                    lambda subset, rule_key:
                    group_issue_reviews_lexical(
                        subset,
                        rule_key,
                        threshold=args.similarity_threshold
                    )
                )

                pipeline.GROUPING_VERSION = (
                    LEXICAL_VERSION
                    + '-t'
                    + format(args.similarity_threshold, '.4f').rstrip('0').rstrip('.')
                )

            if args.grouping_mode == 'semantic':

                from uc01.grouping import (
                    group_issue_reviews_semantic,
                    load_semantic_model,
                    SEMANTIC_VERSION
                )

                e2_reference = pipeline.analyze(request)

                load_semantic_model()

                pipeline.group_issue_reviews = (
                    lambda subset, rule_key:
                    group_issue_reviews_semantic(
                        subset,
                        rule_key,
                        threshold=args.similarity_threshold
                    )
                )

                pipeline.GROUPING_VERSION = (
                    SEMANTIC_VERSION
                    + '-t'
                    + format(args.similarity_threshold, '.4f')
                )

            started = time.perf_counter()
            candidate_out = pipeline.analyze(request)
            elapsed = time.perf_counter() - started

        finally:
            pipeline.load_resources = original_loader

            pipeline.group_issue_reviews = original_grouping

            pipeline.GROUPING_VERSION = original_grouping_version

        expected_ids = {
            str(r.review_id) for r in request.reviews
        }

        candidate_ids = {
            str(r.review_id)
            for r in candidate_out.results
            if r.disposition == 'candidate_issue'
        }

        previous_ids = {
            str(r.review_id)
            for r in outputs[1].results
            if r.disposition == 'candidate_issue'
        }

        members = [
            str(i)
            for c in candidate_out.cases
            for i in c.member_review_ids
        ]

        assert len(candidate_out.results) == len(rows)

        assert {
            str(r.review_id)
            for r in candidate_out.results
        } == expected_ids

        assert len(members) == len(set(members))
        assert set(members) == candidate_ids

        assert all(
            c.frequency == len(c.member_review_ids)
            for c in candidate_out.cases
        )

        old_sentiment = {
            str(r.review_id): r.sentiment
            for r in outputs[1].results
        }

        new_sentiment = {
            str(r.review_id): r.sentiment
            for r in candidate_out.results
        }

        assert old_sentiment == new_sentiment

        primary_counts = Counter(
            r.matched_rule_keys[0]
            for r in candidate_out.results
            if r.matched_rule_keys
        )

        all_match_counts = Counter(
            key
            for r in candidate_out.results
            for key in r.matched_rule_keys
        )

        taxonomy_candidate = {
            'experiment': 'E2_expanded_taxonomy',
            'candidate_rules_sha256': sha(args.candidate_rules),
            'rule_count': len(candidate_rules['issues']),
            'reviews': len(rows),
            'previous_candidate_reviews': len(previous_ids),
            'candidate_reviews': len(candidate_ids),
            'newly_identified_reviews': len(candidate_ids - previous_ids),
            'no_longer_identified_reviews': len(previous_ids - candidate_ids),
            'identification_rate_percent': round(
                100 * len(candidate_ids) / len(rows), 4
            ),
            'previous_cases': len(outputs[1].cases),
            'cases': len(candidate_out.cases),
            'analysis_seconds': round(elapsed, 4),
            'analysis_version': candidate_out.analysis_version,
            'primary_rule_counts': dict(primary_counts),
            'all_rule_match_counts': dict(all_match_counts),
            'multi_rule_reviews': sum(
                len(r.matched_rule_keys) > 1
                for r in candidate_out.results
            ),
            'feedback_retention_percent': 100,
            'sentiment_unchanged': True,
            'human_correctness_evaluated': False,
            'production_artifacts_changed': False
        }

        if e2_reference is not None:

            assert stable(e2_reference) == stable(candidate_out), (
                'Classification changed during grouping experiment'
            )

            def detailed_inference(output):

                return {
                    str(r.review_id): (
                        r.disposition,
                        r.needs_manual_review,
                        tuple(r.matched_rule_keys)
                    )
                    for r in output.results
                }

            assert detailed_inference(e2_reference) == detailed_inference(candidate_out)

            before_cases = len(e2_reference.cases)

            after_cases = len(candidate_out.cases)

            taxonomy_candidate.update({
                'experiment': (
                    'E4_constrained_semantic'
                    if args.grouping_mode == 'semantic'
                    else 'E3_constrained_lexical'
                ),
                'grouping_mode': args.grouping_mode,
                'similarity_threshold': args.similarity_threshold,
                'e2_reference_cases': before_cases,
                (
                    'e4_cases'
                    if args.grouping_mode == 'semantic'
                    else 'e3_cases'
                ): after_cases,
                (
                    'e2_e4_case_reduction_percent'
                    if args.grouping_mode == 'semantic'
                    else 'e2_e3_case_reduction_percent'
                ): (
                    100 * (before_cases - after_cases) / before_cases
                    if before_cases else None
                ),
                (
                    'e2_e4_classification_unchanged'
                    if args.grouping_mode == 'semantic'
                    else 'e2_e3_classification_unchanged'
                ): True
            })

        if args.grouping_mode == 'semantic':

            import os
            from importlib.metadata import version

            model_dir = Path(
                os.environ['UC01_SEMANTIC_MODEL_DIR']
            )

            metadata = json.loads(
                (model_dir / 'maintaingov_model_metadata.json')
                .read_text(encoding='utf-8')
            )

            taxonomy_candidate['semantic_model'] = {
                **metadata,
                'weights_sha256': sha(
                    model_dir / 'model.safetensors'
                ),
                'sentence_transformers_version': version(
                    'sentence-transformers'
                ),
                'transformers_version': version(
                    'transformers'
                ),
                'torch_version': version('torch')
            }

    args.output.mkdir(parents=True, exist_ok=False)
    report = {'app':args.app,'dataset_sha256':sha(args.dataset),'baseline_commit':BASE,'revision_commit':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(), 'comparison':results,'case_reduction_percent':reduction,'feedback_retention_percent':100,'non_grouping_inference_unchanged':True,'human_grouping_correctness_evaluated':False,'end_to_end_tested':False,'artifact_sha256':actual,'notes':'Real dataset provenance must be recorded separately. Timing excludes upload, DB and queue. Review retention here is inference coverage, not database verification.'}
    if taxonomy_candidate is not None:
        report['taxonomy_candidate_comparison'] = taxonomy_candidate
        report['non_grouping_inference_unchanged_scope'] = 'E0 versus E1 only'

    (args.output/'grouping_metrics.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
    (args.output/'artifact_verification.json').write_text(json.dumps({'verified':True,'expected':expected,'actual':actual},indent=2)+'\n',encoding='utf-8')
    with (args.output/'grouping_comparison.csv').open('w',newline='',encoding='utf-8') as f:
        writer=csv.DictWriter(f,fieldnames=list(before));writer.writeheader();writer.writerows(results)
    if args.export_review_evidence:

        import re

        def mask_text(text):

            text = re.sub(
                r'https?://\\S+|www\\.\\S+',
                '[URL]',
                text,
                flags=re.I
            )

            text = re.sub(
                r'[\\w.+-]+@[\\w.-]+\\.[A-Za-z]{2,}',
                '[EMAIL]',
                text
            )

            text = re.sub(
                r'\\d{5,}',
                '[NUMBER]',
                text
            )

            return text


        def review_predictions(output):

            membership = {}

            for case in output.cases:

                for ident in case.member_review_ids:

                    ident = str(ident)

                    if ident in membership:
                        raise RuntimeError(
                            'Duplicate membership'
                        )

                    membership[ident] = case.group_key

            return {
                str(r.review_id): {
                    'candidate': (
                        r.disposition == 'candidate_issue'
                    ),
                    'category': r.category,
                    'sentiment': r.sentiment,
                    'module': r.module,
                    'feature': r.feature,
                    'severity': r.severity,
                    'matched_rules': r.matched_rule_keys,
                    'cluster': membership.get(
                        str(r.review_id)
                    )
                }
                for r in output.results
            }


        experiments = {
            'E0': review_predictions(outputs[0]),
            'E1': review_predictions(outputs[1])
        }

        if e2_reference is not None:

            experiments['E2'] = review_predictions(
                e2_reference
            )

        method = {
            'context': 'E2',
            'lexical': 'E3',
            'semantic': 'E4'
        }[args.grouping_mode]

        experiments[method] = review_predictions(
            candidate_out
        )

        evidence = []

        for index, row in enumerate(rows, start=1):

            ident = str(index)

            evidence.append({
                'sample_id': f'{args.app}-{index:05d}',
                'app': args.app,
                'review_text': mask_text(
                    row['teks_ulasan']
                ),
                'predictions': {
                    method: predictions[ident]
                    for method, predictions
                    in experiments.items()
                }
            })

        (args.output / 'review_evidence.json').write_text(
            json.dumps(
                evidence,
                ensure_ascii=False,
                indent=2
            ),
            encoding='utf-8'
        )

        print('Private review evidence exported.')

    print(json.dumps(report,indent=2))

if __name__ == '__main__':
    main()
