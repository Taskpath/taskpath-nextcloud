# Print a compact table of a results-*.json file from run.mjs.
import json, sys
for f in sys.argv[1:]:
    for x in json.load(open(f)):
        print('==', x['browser'], x['browser_version'], 'NC', x['nextcloud'])
        for a in x['attempts']:
            r = a.get('redeem', {})
            print('  ', a['label'], '| popup', a.get('popup_opened'), '| landed', a.get('landed'),
                  '| Origin', r.get('origin'), '| Referer', r.get('referer'), '| Sec-Fetch-Site', r.get('sec_fetch_site'),
                  '| on 303 target', sorted(a.get('cookies_on_landing') or []), '| next request', sorted(a.get('cookies_on_next_request') or []),
                  '| sent on POST', r.get('cookies_sent_on_post'), '|', a.get('console') or '', a.get('final_url', ''), a.get('error', ''))
