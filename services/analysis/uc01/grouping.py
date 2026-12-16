"""Batch-local issue grouping. No new model or learned artifact required."""
from __future__ import annotations

import re
from collections import defaultdict

import numpy as np
import pandas as pd
from sklearn.cluster import AgglomerativeClustering
from sklearn.feature_extraction.text import TfidfVectorizer

GROUPING_VERSION = "grouping-1"
# Explicit symptom rules from the original domain rules. These represent a
# shared investigation theme, not a verified identical root cause.
SPECIFIC = {
    "login_failure", "login_issue", "application_crash", "slow_application",
    "small_text", "performance_issue",
}
CONTEXTS = (
    ("otp", r"\b(?:otp|kode verifikasi|kode autentikasi)\b"),
    ("password", r"\b(?:password|kata sandi|sandi)\b"),
    ("registration", r"\b(?:registrasi|pendaftaran|daftar akun)\b"),
    ("upload", r"\b(?:upload|unggah|mengunggah)\b"),
    ("payment", r"\b(?:bayar|pembayaran|payment)\b"),
    ("notification", r"\b(?:notifikasi|notification)\b"),
    ("login", r"\b(?:login|log in|masuk akun)\b"),
)


def canonical(text: str) -> str:
    # Existing preprocessing is retained. Whitespace alone is immaterial.
    return " ".join(str(text).split())


def context_key(text: str, rule: str) -> tuple[str, ...]:
    return tuple(k for k, pattern in CONTEXTS
                 if not (k == "login" and rule in {"login_failure", "login_issue"})
                 and re.search(pattern, text))


def lexical_labels(texts: list[str]) -> list[int]:
    """Cluster unique texts; use sparse bounded blocks for larger groups.

    Small groups keep average-linkage cosine distance 0.45. Large groups use
    a more conservative 0.72 representative similarity, not an all-pairs
    dense feature matrix or a text-only fallback. Zero-vector rows stay apart.
    """
    if len(texts) <= 1:
        return [0] * len(texts)
    try:
        matrix = TfidfVectorizer(ngram_range=(1, 2), min_df=1, max_features=6000).fit_transform(texts)
    except ValueError as exc:
        if "empty vocabulary" not in str(exc):
            raise
        return list(range(len(texts)))
    active = np.flatnonzero(matrix.getnnz(axis=1))
    if len(active) <= 1:
        return list(range(len(texts)))
    result = [-1] * len(texts)
    m = matrix[active]
    if len(active) <= 600:
        labels = AgglomerativeClustering(n_clusters=None, distance_threshold=0.45,
                                         metric="cosine", linkage="average").fit_predict(m.toarray())
        for i, label in zip(active, labels):
            result[int(i)] = int(label)
        next_label = int(max(labels)) + 1
    else:
        # Sparse multiplication only allocates 128 x N similarities at a time.
        # Compare to existing representatives, never chain via non-representative texts.
        reps: list[int] = []
        rep_labels: list[int] = []
        next_label = 0
        for start in range(0, len(active), 128):
            stop = min(start + 128, len(active))
            block = (m[start:stop] @ m[:stop].T).toarray()
            for local, i in enumerate(range(start, stop)):
                if reps:
                    scores = block[local, reps]
                    best = int(np.argmax(scores))
                    if scores[best] >= 0.72:
                        result[int(active[i])] = rep_labels[best]
                        continue
                reps.append(i)
                rep_labels.append(next_label)
                result[int(active[i])] = next_label
                next_label += 1
    for i, label in enumerate(result):
        if label < 0:
            result[i] = next_label
            next_label += 1
    return result


def group_issue_reviews(subset: pd.DataFrame, rule_key: str) -> list[int]:
    """One review -> at most one cluster; stable for permutations of the input.

    Specific symptoms are grouped by known context, but multi-rule matches are
    not absorbed into unambiguous groups. Requests group only identical normalized
    text (different feature needs must not be merged just for sharing boilerplate).
    Other rules retain lexical similarity with bounded memory.
    """
    buckets: dict[tuple, list[tuple[int, str]]] = defaultdict(list)
    for pos, (_, row) in enumerate(subset.iterrows()):
        text = canonical(row["clean_text"])
        matches = tuple(sorted(row.get("matched_rule_keys", [rule_key])))
        context = context_key(text, rule_key)
        buckets[(matches, context)].append((pos, text))
    result = [-1] * len(subset)
    groups: list[list[tuple[int, str]]] = []
    for key in sorted(buckets):
        members = buckets[key]
        by_text: dict[str, list[tuple[int, str]]] = defaultdict(list)
        for pos, text in members:
            by_text[text].append((pos, text))
        texts = sorted(by_text)
        if rule_key in SPECIFIC and key[0] == (rule_key,):
            groups.append(members)
        elif rule_key == "feature_request":
            groups.extend(by_text[text] for text in texts)
        else:
            merged: dict[int, list[tuple[int, str]]] = defaultdict(list)
            for text, label in zip(texts, lexical_labels(texts)):
                merged[label].extend(by_text[text])
            groups.extend(sorted(merged.values(), key=lambda rows: min(t for _, t in rows)))
    for label, members in enumerate(groups):
        for pos, _ in members:
            result[pos] = label
    assert all(label >= 0 for label in result)
    return result


# Experimental E3. Existing grouping remains unchanged.

LEXICAL_VERSION = "lexical-1"

EXTRA_CONTEXTS = (
    ("android", r"\bandroid\b"),
    ("ios", r"\b(?:ios|iphone|ipad)\b"),
    ("google", r"\bgoogle\b"),
    ("email", r"\b(?:email|e mail)\b"),
    ("phone", r"\b(?:nomor hp|nomor telepon)\b"),
    ("profile", r"\bprofil\b"),
    ("history", r"\briwayat\b"),
    ("homepage", r"\b(?:beranda|halaman utama)\b"),
    ("dark_mode", r"\b(?:mode gelap|tema gelap|dark mode)\b"),
    ("light_mode", r"\b(?:mode terang|tema terang|light mode)\b"),
)


def lexical_context(text, rule_key):

    text = canonical(text).casefold()

    base = context_key(text, rule_key)

    extra = tuple(
        name
        for name, pattern in EXTRA_CONTEXTS
        if re.search(pattern, text)
    )

    return tuple(sorted(set(base + extra)))


def hybrid_lexical_vectors(texts):

    from scipy.sparse import hstack, csr_matrix
    from sklearn.preprocessing import normalize

    configurations = [
        (
            0.60,
            TfidfVectorizer(
                analyzer="word",
                ngram_range=(1, 2),
                token_pattern=r"(?u)\b\w+\b",
                sublinear_tf=True,
                max_features=12000,
                dtype=np.float32,
            )
        ),
        (
            0.40,
            TfidfVectorizer(
                analyzer="char_wb",
                ngram_range=(3, 5),
                sublinear_tf=True,
                max_features=20000,
                dtype=np.float32,
            )
        ),
    ]

    matrices = []

    for weight, vectorizer in configurations:

        try:
            matrix = vectorizer.fit_transform(texts)

        except ValueError as exc:

            if "empty vocabulary" not in str(exc):
                raise

            continue

        matrices.append(
            matrix.multiply(np.sqrt(weight))
        )

    if not matrices:

        return csr_matrix(
            (len(texts), 1),
            dtype=np.float32
        )

    combined = hstack(
        matrices,
        format="csr"
    )

    return normalize(combined, norm="l2")


def constrained_lexical_labels(
    texts,
    threshold=0.60,
    vectorizer=None
):

    if not 0 < threshold <= 1:
        raise ValueError("Invalid similarity threshold")

    if len(texts) <= 1:
        return [0] * len(texts)

    from scipy.sparse import issparse

    matrix = (
        vectorizer or hybrid_lexical_vectors
    )(texts)

    sparse = issparse(matrix)

    if matrix.shape[0] != len(texts):
        raise ValueError("Invalid vector count")

    clusters = []
    labels = [-1] * len(texts)

    for i in range(len(texts)):

        empty = (
            matrix[i].nnz == 0
            if sparse
            else not np.any(matrix[i])
        )

        if empty:

            labels[i] = len(clusters)
            clusters.append([i])
            continue

        scores = matrix[:i] @ matrix[i].T

        similarities = (
            scores.toarray().ravel()
            if sparse
            else np.asarray(scores).ravel()
        )

        eligible = []

        for label, members in enumerate(clusters):

            scores = similarities[members]

            # No chaining through only one similar member.
            if float(scores.min()) >= threshold:

                eligible.append((
                    float(scores.mean()),
                    label
                ))

        if eligible:

            _, label = max(
                eligible,
                key=lambda item: (
                    item[0],
                    -item[1]
                )
            )

            clusters[label].append(i)
            labels[i] = label

        else:

            labels[i] = len(clusters)
            clusters.append([i])

    assert all(label >= 0 for label in labels)

    return labels


def group_issue_reviews_lexical(
    subset,
    rule_key,
    threshold=0.60,
    vectorizer=None
):

    buckets = defaultdict(list)

    for pos, (_, row) in enumerate(subset.iterrows()):

        text = canonical(row["clean_text"])

        matches = tuple(sorted(
            row.get(
                "matched_rule_keys",
                [rule_key]
            )
        ))

        context = lexical_context(text, rule_key)

        buckets[(matches, context)].append(
            (pos, text)
        )

    result = [-1] * len(subset)

    next_label = 0

    for key in sorted(buckets):

        by_text = defaultdict(list)

        for pos, text in buckets[key]:
            by_text[text].append(pos)

        texts = sorted(by_text)

        labels = constrained_lexical_labels(
            texts,
            threshold=threshold,
            vectorizer=vectorizer
        )

        mapping = {}

        for text, label in zip(texts, labels):

            if label not in mapping:

                mapping[label] = next_label
                next_label += 1

            for pos in by_text[text]:

                result[pos] = mapping[label]

    assert all(label >= 0 for label in result)

    return result



# E4 semantic clustering

from functools import lru_cache

SEMANTIC_VERSION = "semantic-1"


@lru_cache(maxsize=1)
def load_semantic_model():

    import os
    from pathlib import Path

    import torch
    from sentence_transformers import SentenceTransformer

    model_path = os.environ.get(
        "UC01_SEMANTIC_MODEL_DIR"
    )

    if not model_path:
        raise RuntimeError(
            "UC01_SEMANTIC_MODEL_DIR is not configured"
        )

    directory = Path(model_path)

    if not (directory / "model.safetensors").is_file():
        raise RuntimeError(
            "Semantic model weights not found"
        )

    torch.set_num_threads(4)

    return SentenceTransformer(
        str(directory),
        device="cpu",
        local_files_only=True,
        trust_remote_code=False,
        model_kwargs={"use_safetensors": True}
    )


def semantic_vectors(texts):

    model = load_semantic_model()

    vectors = np.asarray(
        model.encode(
            texts,
            batch_size=32,
            normalize_embeddings=True,
            convert_to_numpy=True,
            show_progress_bar=False
        ),
        dtype=np.float32
    )

    if vectors.shape != (len(texts), 384):
        raise RuntimeError("Unexpected embedding shape")

    if not np.isfinite(vectors).all():
        raise RuntimeError("Non-finite embeddings")

    return vectors


def group_issue_reviews_semantic(
    subset,
    rule_key,
    threshold=0.78
):

    return group_issue_reviews_lexical(
        subset,
        rule_key,
        threshold=threshold,
        vectorizer=semantic_vectors
    )
