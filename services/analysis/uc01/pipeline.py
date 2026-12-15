"""UC01 inference pipeline, ported from MaintainGov_UC01_run.ipynb cells 28, 71, 73.

Do not confuse draft category/severity/grouping rules with gold-label models.
"""
from __future__ import annotations

import os
import hashlib
import json
from functools import lru_cache
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
import sklearn
from collections import Counter, OrderedDict
from threading import RLock
from .grouping import GROUPING_VERSION, group_issue_reviews

from .maintain_gov_preprocess import feature_frame, normalize_text
from .schemas import AnalysisResponse, AnalyzeRequest, CaseResult, ReviewResult

ARTIFACT_DIR = Path(os.environ.get("UC01_ARTIFACT_DIR", Path(__file__).resolve().parent.parent / "artifacts"))
SEVERITY_VALUE = {"low": 1, "medium": 2, "high": 3}
NEGATORS = {"tidak", "bukan", "belum", "jangan"}
BOUNDARIES = {".", ",", "!", "?", ";", ":", "tapi", "tetapi", "namun"}


@lru_cache(maxsize=1)
def load_resources():
    # joblib/pickle artifacts must come from a trusted, locally audited source only.
    # Preserve exact model training version; sklearn pickles are not cross-version stable.
    if sklearn.__version__ != "1.6.1":
        raise RuntimeError(
            f"Artefak Colab dilatih menggunakan scikit-learn 1.6.1, "
            f"tetapi runtime ini memakai {sklearn.__version__}. "
            "Install requirements.txt pada virtual environment Python 3.13 terlebih dahulu."
        )
    model = joblib.load(ARTIFACT_DIR / "sentiment_pipeline.joblib")
    slang = json.loads((ARTIFACT_DIR / "slang_map.json").read_text(encoding="utf-8"))
    rules = json.loads((ARTIFACT_DIR / "domain_rules.json").read_text(encoding="utf-8"))
    signature = hashlib.sha256(json.dumps(rules, sort_keys=True).encode()).hexdigest()[:12]
    return model, slang, rules, signature


def is_negated(tokens: list[str], index: int) -> bool:
    # Identik dengan notebook: satu atau tiga negasi dalam 3 token sebelumnya membalik makna.
    previous = []
    for token in reversed(tokens[max(0, index - 3):index]):
        if token in BOUNDARIES:
            break
        previous.append(token)
    return sum(token in NEGATORS for token in previous) % 2 == 1


def domain_matches(tokens: list[str], phrase: str) -> bool:
    words = phrase.split()
    return any(
        tokens[i:i + len(words)] == words and not is_negated(tokens, i)
        for i in range(len(tokens) - len(words) + 1)
    )


def domain_result(text: str, rules: dict) -> dict:
    tokens = text.split()
    matches = [
        rule for rule in rules["issues"]
        if any(domain_matches(tokens, phrase) for phrase in rule["phrases"])
    ]
    matches.sort(key=lambda r: (-SEVERITY_VALUE[r["severity"]], r["key"]))
    rule = matches[0] if matches else None
    return {
        "rule_key": rule["key"] if rule else None,
        "category": rule["category"] if rule else "other",
        "severity": rule["severity"] if rule else None,
        "issue": rule["title"] if rule else None,
        "module": rule["module"] if rule else None,
        "feature": rule["feature"] if rule else None,
        "matched_rule_keys": [item["key"] for item in matches],
        "needs_manual_review": not rule or len(matches) > 1 or rule["key"] == "feature_request",
    }


def case_priority(severity: str, frequency: int) -> float:
    return round(100 * (0.7 * SEVERITY_VALUE[severity] / 3 + 0.3 * min(frequency / 10, 1)), 2)


# Cache only independent text inference; never cache grouping, IDs or scores.
# A process restart or replacement of loaded resources invalidates the cache.
# The byte limit bounds serialized payloads, not total Python heap usage.
_CACHE_MAX_ENTRIES = 10_000
_CACHE_MAX_BYTES = 16 * 1024 * 1024
_cache_lock = RLock()
_cache = OrderedDict()
_cache_bytes = 0
_cache_resources = None


def clear_inference_cache():
    global _cache_bytes, _cache_resources
    with _cache_lock:
        _cache.clear()
        _cache_bytes = 0
        _cache_resources = None


def _infer_texts(texts, model, slang, rules):
    if not texts:
        return []
    features = feature_frame(texts, slang)
    predictions = list(model.predict(features))
    if len(predictions) != len(texts):
        raise RuntimeError("Inference result count mismatch")
    return [dict(domain_result(str(features.iloc[i]["clean_text"]), rules),
                 clean_text=str(features.iloc[i]["clean_text"]), sentiment=str(prediction))
            for i, prediction in enumerate(predictions)]


def _cached_texts(texts, resources, scope):
    global _cache_bytes, _cache_resources
    model, slang, rules, signature = resources
    if scope is None:
        return _infer_texts(texts, model, slang, rules), 0
    with _cache_lock:
        if (_cache_resources is None
                or any(a is not b for a, b in zip(_cache_resources[:3], resources[:3]))
                or _cache_resources[3] != signature):
            clear_inference_cache()
            _cache_resources = resources
        keys = [(scope, hashlib.sha256(text.encode("utf-8")).hexdigest()) for text in texts]
        rows = [None] * len(texts)
        missing = []
        for i, key in enumerate(keys):
            payload = _cache.get(key)
            if payload is None:
                missing.append(i)
            else:
                _cache.move_to_end(key)
                rows[i] = json.loads(payload)
        # Only earlier calls count as cache hits. Keep vectorized inference
        # for all misses, including identical texts first seen in this batch.
        computed = _infer_texts([texts[i] for i in missing], model, slang, rules)
        for i, row in zip(missing, computed):
            rows[i] = row
            payload = json.dumps(row, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
            if len(payload) > _CACHE_MAX_BYTES:
                continue
            old = _cache.pop(keys[i], None)
            if old is not None:
                _cache_bytes -= len(old)
            _cache[keys[i]] = payload
            _cache_bytes += len(payload)
            while len(_cache) > _CACHE_MAX_ENTRIES or _cache_bytes > _CACHE_MAX_BYTES:
                _, evicted = _cache.popitem(last=False)
                _cache_bytes -= len(evicted)
        return rows, len(texts) - len(missing)


def analyze(request: AnalyzeRequest, *, cache_scope=None, metrics=None) -> AnalysisResponse:
    resources = load_resources()
    model, slang, rules, signature = resources
    source_texts = [review.text for review in request.reviews]
    inferred, hits = _cached_texts(source_texts, resources, cache_scope)
    if metrics is not None:
        metrics.update(rows=len(source_texts), hits=hits, misses=len(source_texts) - hits)
    working_rows = []
    for review, row in zip(request.reviews, inferred):
        clean_text = row["clean_text"]
        working_rows.append({**row, "review_id": review.review_id,
                             "text_group": hashlib.sha256(clean_text.encode()).hexdigest(),
                             "case_group": None})

    df = pd.DataFrame(working_rows)
    candidates = df[df["rule_key"].notna()]
    for key, subset in candidates.groupby("rule_key", sort=True):
        cluster_ids = group_issue_reviews(subset, key)
        for pos, cluster_id in zip(subset.index, cluster_ids):
            df.at[pos, "case_group"] = f"{key}:cluster_{cluster_id:04d}"

    results: list[ReviewResult] = []
    for row in df.to_dict(orient="records"):
        results.append(ReviewResult(
            review_id=row["review_id"],
            category=row["category"],
            sentiment=row["sentiment"],
            severity=row["severity"],
            issue=row["issue"],
            module=row["module"],
            feature=row["feature"],
            group_key=row["case_group"],
            needs_manual_review=row["needs_manual_review"],
            matched_rule_keys=row["matched_rule_keys"],
            disposition="candidate_issue" if row["rule_key"] else "needs_manual_review",
        ))

    lookup = {rule["key"]: rule for rule in rules["issues"]}
    cases: list[CaseResult] = []
    rule_group_counts = Counter(k.split(":cluster_")[0] for k in df["case_group"].dropna().unique())
    for group_key, subset in df[df["case_group"].notna()].groupby("case_group", sort=True):
        rule = lookup[subset["rule_key"].iloc[0]]
        suffix = f" (Kelompok {int(group_key.rsplit(chr(95), 1)[1]) + 1})" if rule_group_counts[rule["key"]] > 1 else ""
        cases.append(CaseResult(
            group_key=group_key,
            member_review_ids=list(subset["review_id"]),
            title=rule["title"][:200 - len(suffix)] + suffix,
            summary=f"{len(subset)} ulasan cocok dengan aturan {rule['key']}; perlu review konteks.",
            category=rule["category"],
            severity=rule["severity"],
            module=rule["module"],
            feature=rule["feature"],
            frequency=int(len(subset)),
            priority_score=case_priority(rule["severity"], int(len(subset))),
            recommendation=rule["recommendation"],
        ))
    cases.sort(key=lambda case: (-case.priority_score, case.group_key))

    member_ids = [str(id) for case in cases for id in case.member_review_ids]
    assert len(member_ids) == len(set(member_ids)), "Satu ulasan masuk lebih dari satu case"
    assert len(member_ids) == int(len(candidates)), "Ada candidate issue belum masuk case"

    return AnalysisResponse(
        analysis_version=f"colab-1.2-{GROUPING_VERSION}-{signature}",
        batch_id=request.batch_id,
        rules_status=rules["status"],
        results=results,
        cases=cases,
        warnings=[
            "Prediksi sentimen menggunakan proksi rating; bukan gold sentiment manusia.",
            "Aturan category, severity, issue grouping, dan priority masih draf dan memerlukan validasi.",
            "sentiment_lexicon=null karena lexicon lengkap tidak termasuk artefak privat yang diekspor.",
            "Maintenance Case belum dipersistenkan; backend Laravel harus menyimpan hasilnya.",
        ],
        summary={
            "total_reviews": len(results),
            "candidate_issue_reviews": int(len(candidates)),
            "manual_review_reviews": int(sum(row.disposition == "needs_manual_review" for row in results)),
            "candidate_cases": len(cases),
        },
    )
