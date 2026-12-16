"""Reuse must be invisible to batch results and scoped to trusted inputs."""
import pytest
from uc01 import pipeline as p
from uc01.schemas import AnalyzeRequest


class Model:
    def __init__(self):
        self.rows = 0

    def predict(self, frame):
        self.rows += len(frame)
        return ["negative"] * len(frame)


@pytest.fixture
def resources(monkeypatch):
    p.clear_inference_cache()
    model = Model()
    rules = {"status": "draft_pending_team_review", "issues": [dict(
        key="login_failure", phrases=["gagal login"], category="defect",
        severity="high", title="Login gagal", module="auth", feature="login",
        recommendation="Periksa login")]}
    res = [model, {}, rules, "test-signature"]
    monkeypatch.setattr(p, "load_resources", lambda: tuple(res))
    yield res
    p.clear_inference_cache()


def run(texts, scope=None, base=1):
    metrics = {}
    out = p.analyze(AnalyzeRequest(batch_id=base, reviews=[dict(review_id=base+i, text=t)
        for i,t in enumerate(texts)]), cache_scope=scope, metrics=metrics)
    return out.model_dump(), metrics


def test_hits_and_batch_grouping_recomputed(resources):
    m = resources[0]
    _, first = run(["gagal login", "gagal login otp"], "scope-a")
    assert first == dict(rows=2, hits=0, misses=2)
    cold, _ = run(["gagal login", "gagal login password", "gagal login"], base=10)
    before = m.rows
    warm, stats = run(["gagal login", "gagal login password", "gagal login"], "scope-a", 10)
    assert stats == dict(rows=3, hits=2, misses=1)
    assert m.rows-before == 1 and warm == cold
    assert sum(len(c["member_review_ids"]) for c in warm["cases"]) == 3
    assert {r["review_id"] for r in warm["results"]} == {10,11,12}


def test_scope_and_unidentified_bypass(resources):
    run(["gagal login"], "a")
    assert run(["gagal login"], "b")[1]["hits"] == 0
    assert run(["gagal login"])[1]["hits"] == 0
    assert run(["gagal login"], "a")[1]["hits"] == 1
    assert run(["Gagal login"], "a")[1]["hits"] == 0


def test_resource_replacement_invalidates(resources):
    run(["gagal login"], "a")
    resources[0] = Model()
    assert run(["gagal login"], "a")[1]["hits"] == 0
    assert resources[0].rows == 1
    resources[3] = "new-signature"
    assert run(["gagal login"], "a")[1]["hits"] == 0


def test_lru_and_byte_limits(resources, monkeypatch):
    monkeypatch.setattr(p, "_CACHE_MAX_ENTRIES", 2)
    run(["gagal login", "gagal login otp", "gagal login password"], "a")
    assert len(p._cache) == 2
    assert run(["gagal login"], "a")[1]["hits"] == 0
    p.clear_inference_cache()
    monkeypatch.setattr(p, "_CACHE_MAX_BYTES", 1)
    run(["gagal login"], "a")
    assert len(p._cache) == 0 and p._cache_bytes == 0


def test_failed_inference_not_cached(resources, monkeypatch):
    with monkeypatch.context() as patch:
        def fail(frame):
            raise RuntimeError("synthetic error")
        patch.setattr(resources[0], "predict", fail)
        with pytest.raises(RuntimeError):
            run(["gagal login"], "a")
    assert run(["gagal login"], "a")[1]["hits"] == 0


def test_wire_response_body_unchanged_and_metrics(client_for_reuse, resources):
    payload = {"batch_id": 1, "reviews": [{"review_id": 1, "text": "gagal login", "rating": 1}]}
    client = client_for_reuse
    cold = client.post("/internal/v1/analyze", json=payload)
    first = client.post("/internal/v1/analyze", json=payload, headers={"X-MG-Inference-Scope": "a"*64})
    warm = client.post("/internal/v1/analyze", json=payload, headers={"X-MG-Inference-Scope": "a"*64})
    assert cold.status_code == first.status_code == warm.status_code == 200
    assert cold.json() == first.json() == warm.json()
    assert first.headers["X-MG-Inference-Hits"] == "0"
    assert warm.headers["X-MG-Inference-Hits"] == "1"
    assert client.post("/internal/v1/analyze", json=payload, headers={"X-MG-Inference-Scope": "bad"}).status_code == 422


@pytest.fixture
def client_for_reuse():
    from fastapi.testclient import TestClient
    from main import app
    return TestClient(app)
