import pandas as pd
from uc01.grouping import group_issue_reviews, lexical_labels


def group(texts, rule="login_failure", matches=None):
    frame = pd.DataFrame({"clean_text": texts, "matched_rule_keys": matches or [[rule] for _ in texts]})
    return group_issue_reviews(frame, rule)


def test_specific_symptom_paraphrases_group():
    assert len(set(group(["login gagal", "tidak bisa masuk akun", "selalu gagal login"]))) == 1


def test_distinct_contexts_remain_separate():
    assert len(set(group(["login gagal", "otp login gagal", "password login gagal"]))) == 3


def test_multirule_not_absorbed_into_clear_issue():
    assert len(set(group(["login gagal", "login gagal aplikasi crash"], matches=[["login_failure"], ["login_failure", "application_crash"]]))) == 2


def test_feature_requests_exact_only():
    labels = group(["mohon tambah mode gelap", "mohon tambah mode gelap", "mohon tambah mode terang"], "feature_request")
    assert labels[0] == labels[1] != labels[2]


def test_large_specific_group_and_review_retention():
    texts = [f"login gagal percobaan {i}" for i in range(1000)]
    labels = group(texts)
    assert len(labels) == 1000 and len(set(labels)) == 1


def test_large_lexical_group_runs_without_dense_full_matrix():
    texts = [f"gagal upload dokumen berulang kali error {i}" for i in range(601)]
    labels = lexical_labels(texts)
    assert len(labels) == 601
    assert len(set(labels)) < len(texts)


def test_permutation_invariance():
    texts = ["login gagal", "otp login gagal", "tidak bisa login", "password login gagal"]
    assert group(texts) == list(reversed(group(list(reversed(texts)))))


def test_empty_vocabulary():
    assert lexical_labels(["!", "?"]) == [0, 1]


from uc01.grouping import (
    group_issue_reviews_lexical,
    constrained_lexical_labels,
    hybrid_lexical_vectors,
)


def lexical_group(texts, rule="login_failure"):

    frame = pd.DataFrame({
        "clean_text": texts,
        "matched_rule_keys": [
            [rule] for _ in texts
        ],
    })

    return group_issue_reviews_lexical(
        frame,
        rule
    )


def test_e3_preserves_exact_duplicates():

    labels = lexical_group([
        "login gagal",
        "login gagal",
        "login gagal",
    ])

    assert labels == [0, 0, 0]


def test_e3_keeps_distinct_platforms_separate():

    labels = lexical_group([
        "login gagal android",
        "login gagal ios",
    ])

    assert labels[0] != labels[1]


def test_e3_keeps_distinct_features_separate():

    labels = lexical_group(
        [
            "mohon tambah mode gelap",
            "mohon tambah mode terang",
        ],
        rule="feature_request"
    )

    assert labels[0] != labels[1]


def test_e3_permutation_invariance():

    texts = [
        "login gagal android",
        "login gagal android",
        "login gagal ios",
        "otp login gagal",
    ]

    forward = lexical_group(texts)

    backward = lexical_group(
        list(reversed(texts))
    )

    assert forward == list(reversed(backward))


def test_e3_complete_link_constraint():

    texts = [
        "gagal upload dokumen",
        "gagal upload dokumen foto",
        "foto tidak bisa diunggah",
        "gagal upload dokumen berulang",
    ]

    threshold = 0.60

    labels = constrained_lexical_labels(
        texts,
        threshold=threshold
    )

    vectors = hybrid_lexical_vectors(texts)

    similarity = (
        vectors @ vectors.T
    ).toarray()

    for i in range(len(texts)):

        for j in range(i):

            if labels[i] == labels[j]:

                assert similarity[i, j] >= (
                    threshold - 1e-6
                )


def test_e3_empty_text_vectors():

    labels = constrained_lexical_labels(
        ["", " "]
    )

    assert len(labels) == 2
    assert labels[0] != labels[1]



import numpy as np


def test_e4_dense_vectors_group_similar_reviews():

    vectors = np.array([
        [1.0, 0.0],
        [0.98, 0.199],
        [0.0, 1.0],
    ], dtype=np.float32)

    vectors /= np.linalg.norm(
        vectors, axis=1, keepdims=True
    )

    labels = constrained_lexical_labels(
        ["first", "similar", "different"],
        threshold=0.78,
        vectorizer=lambda texts: vectors
    )

    assert labels[0] == labels[1]
    assert labels[0] != labels[2]


def test_e4_dense_vectors_prevent_chaining():

    angles = np.deg2rad([0, 30, 60])

    vectors = np.column_stack([
        np.cos(angles),
        np.sin(angles)
    ])

    labels = constrained_lexical_labels(
        ["a", "b", "c"],
        threshold=0.78,
        vectorizer=lambda texts: vectors
    )

    assert labels[0] == labels[1]
    assert labels[0] != labels[2]


def test_e4_rejects_wrong_vector_count():

    import pytest

    with pytest.raises(ValueError):

        constrained_lexical_labels(
            ["a", "b"],
            threshold=0.78,
            vectorizer=lambda texts: np.zeros((1, 2))
        )


def test_e4_zero_vectors_remain_separate():

    labels = constrained_lexical_labels(
        ["a", "b"],
        threshold=0.78,
        vectorizer=lambda texts: np.zeros((2, 2))
    )

    assert labels[0] != labels[1]
