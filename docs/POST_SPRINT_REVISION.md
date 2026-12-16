# Post-sprint revision: CSV compatibility and case consolidation

Baseline: `967f29db79717c71c2cdcef80985758b3a180729`. No retraining, new learned model, database migration, API schema change or rewrite of historical records.

## CSV contract

UTF-8, comma separated, one application per file. Keep a descriptive filename. The parser accepts exactly one alias per required field (case-insensitive, trimmed):

| Field | Supported headers |
| --- | --- |
| ID | reviewId, review_id, id |
| Text | Review Teks, text, content, review, comment, teks_ulasan, review_text |
| Rating | rating, score, stars |
| Date | date, at, created_at, review_date, tanggal_ulasan |

Dates: `YYYY-MM-DD HH:MM:SS`, `YYYY-MM-DD`, `YYYY-MM-DDTHH:MM:SS`, ISO with explicit offset or Z. Date-only uses midnight as a storage convention; explicit offset converts to UTC; naive timestamps retain their original clock value. Ambiguous aliases, invalid fields and duplicate IDs fail. If `app_id`, `app_name`, `package_name` are present, each must be nonempty and constant within the batch. Without these fields, one-app-per-file is a user responsibility, not a verified identity. Existing 10 MB / 10,000 row limits remain. Use the original four headers when preparing datasets if in doubt.

## Grouping

Known specific symptom rules consolidate within the batch and compatible detected context. Multi-rule matches are kept separate from clear single-rule matches. Feature requests consolidate exact normalized duplicates only; other rules retain lexical clustering with bounded blocks for large groups. Different clusters sharing a rule title receive numbered suffixes. These groups are candidate investigations, not proven identical root causes; human validation remains required. No cross-batch merge; historical cases are not altered. Existing priority formula and member review IDs remain unchanged.

## Verify

Run Python tests with the original pinned environment; run Laravel tests, frontend typecheck/build and Playwright/BDD against an isolated test database. CI artifacts are synthetic; never generate them over original model artifacts. The real-model evaluator checks original hashes and compares frozen vs revised inference using the actual Laravel CSV parser. It does not write DB records or raw review text to reports.

Example from repo root (PowerShell):

```powershell
.\services\analysis\.venv\Scripts\python.exe scripts/evaluate_case_grouping.py --dataset "data/input/tangerang-live.csv" --app tangerang-live --output "tmp/revision/tangerang-live"
```

Repeat on separately collected JAKI and Sapawarga CSVs, recording source URLs, dates and dataset hashes. Output is aggregate JSON and CSV. The script requires the original private artifacts, local Laravel dependencies and the baseline git commit. Human review of grouping correctness and actual end-to-end evidence are separate gates. Never represent synthetic fixtures as real application reviews. No measured improvement is claimed until runs complete.
