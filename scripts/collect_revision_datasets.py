"""Optional local collection of public Google Play reviews for evaluation only.
Use only if source terms and your research permission allow; no access bypass.
Install google-play-scraper in a separate venv, not the runtime environment.
"""
import argparse
import csv
import hashlib
import json
import time
from datetime import datetime, timezone
from pathlib import Path

APPS = {'jaki':'id.go.jakarta.smartcity.jaki','sapawarga':'com.sapawarga.jds'}


def main():
    p=argparse.ArgumentParser()
    p.add_argument('--app', choices=APPS, required=True)
    p.add_argument('--limit', type=int, default=500)
    p.add_argument('--output', type=Path, required=True)
    args=p.parse_args()
    if not 1 <= args.limit <= 1000: p.error('Limit 1–1000 per collection')
    if args.output.exists() or args.output.with_suffix('.provenance.json').exists(): p.error('Choose a new output path')
    from google_play_scraper import Sort, reviews
    app=APPS[args.app]; token=None; scanned=0; rows=[]; seen=set()
    while scanned < args.limit:
        batch, token=reviews(app, lang='id', country='id', sort=Sort.NEWEST, count=min(100,args.limit-scanned), continuation_token=token)
        if not batch: break
        scanned+=len(batch)
        for r in batch:
            ident=r.get('reviewId'); content=r.get('content'); score=r.get('score'); at=r.get('at')
            if not isinstance(ident,str) or not ident or len(ident)>100 or ident in seen or not isinstance(content,str) or not content.strip() or len(content)>10000 or score not in range(1,6) or not isinstance(at,datetime): continue
            seen.add(ident)
            rows.append({'reviewId':ident,'content':content,'score':score,'at':at.strftime('%Y-%m-%d %H:%M:%S'),'app_id':app})
        if token is None or scanned >= args.limit: break
        time.sleep(1)
    if not rows: raise SystemExit('No valid reviews retrieved; do not create substitute synthetic data.')
    args.output.parent.mkdir(parents=True,exist_ok=True)
    with args.output.open('x',newline='',encoding='utf-8') as f:
        writer=csv.DictWriter(f,fieldnames=list(rows[0]));writer.writeheader();writer.writerows(rows)
    meta={'app':args.app,'app_id':app,'source_url':'https://play.google.com/store/apps/details?id='+app,'retrieved_at':datetime.now(timezone.utc).isoformat(),'requested_limit':args.limit,'scanned':scanned,'valid_unique':len(rows),'sha256':hashlib.sha256(args.output.read_bytes()).hexdigest(),'language_parameter':'id','country':'id','sort':'newest','timestamp_note':'Stored as returned clock time without claiming source timezone. Language parameter is not a guarantee of Indonesian-language text. Sample is not exhaustive.'}
    args.output.with_suffix('.provenance.json').write_text(json.dumps(meta,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(meta,indent=2))

if __name__=='__main__': main()
