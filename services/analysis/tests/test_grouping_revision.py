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
