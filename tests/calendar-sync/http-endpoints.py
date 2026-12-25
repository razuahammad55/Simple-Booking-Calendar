#!/usr/bin/env python3
"""HTTP checks for the disposable WordPress fixture created by wordpress-integration.php."""
import json
import os
import pathlib
import urllib.error
import urllib.parse
import urllib.request

base = os.environ.get('WP_TEST_BASE', '').rstrip('/')
state_path = os.environ.get('BBE_FIXTURE_STATE', '')
if not base or not state_path:
    raise SystemExit('Set WP_TEST_BASE and BBE_FIXTURE_STATE for a disposable test site.')
state = json.loads(pathlib.Path(state_path).read_text())
host = os.environ.get('WP_TEST_HOST', '')
headers = {'Cookie': 'playground_auto_login_already_happened=1'}
if host:
    headers.update({'Host': host, 'X-Forwarded-Proto': 'https'})
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPRedirectHandler())
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def request(path, method='GET'):
    req = urllib.request.Request(base + path, method=method, headers=headers)
    try:
        with opener.open(req, timeout=30) as response:
            return response.status, response.headers, response.read()
    except urllib.error.HTTPError as error:
        return error.code, error.headers, error.read()


status, response_headers, body = request(state['suite_path'])
check(status == 200, 'published suite export responds 200')
check(response_headers.get_content_type() == 'text/calendar', 'calendar content type')
check('no-store' in response_headers.get('Cache-Control', ''), 'private export is not cached')
check(response_headers.get('X-Robots-Tag') == 'noindex, nofollow', 'feed excludes search indexing')
check(body.startswith(b'BEGIN:VCALENDAR') and body.rstrip().endswith(b'END:VCALENDAR'), 'complete calendar body')
check(b'Private Guest' not in body and b'guest@example.test' not in body, 'guest details not exported')
check(b'booking-FIX-' in body, 'website bookings included')
status, head_headers, head_body = request(state['suite_path'], 'HEAD')
check(status == 200 and not head_body and head_headers.get_content_type() == 'text/calendar', 'HEAD returns headers without body')
status, _, _ = request(state['suite_path'], 'POST')
check(status == 404, 'non-read methods rejected')
status, _, _ = request('/calendar/not-a-valid-private-token.ics')
check(status == 404, 'unknown token rejected')
status, _, body = request('/?' + urllib.parse.urlencode({'bbe_ical': state['root_token']}))
check(status == 200 and body.startswith(b'BEGIN:VCALENDAR'), '1.5.1 query link remains valid')
status, _, body = request('/calendar/' + state['root_token'] + '.ics')
check(status == 200 and body.startswith(b'BEGIN:VCALENDAR'), '1.5.1 path link remains valid')
for post, token in ((state['legacy_post'], state['legacy_token']), (state['root_post'], state['both_legacy_token'])):
    query = urllib.parse.urlencode({'bbe_calendar': post, 'bbe_key': token, 'bbe_file': 'availability.ics'})
    status, _, body = request('/?' + query)
    check(status == 200 and body.startswith(b'BEGIN:VCALENDAR'), '1.5.5 query link remains valid')
query = urllib.parse.urlencode({'bbe_calendar': state['legacy_post'], 'bbe_key': 'invalid', 'bbe_file': 'availability.ics'})
status, _, _ = request('/?' + query)
check(status == 404, 'invalid 1.5.5 token rejected')
print(f'HTTP exports: {checks} assertions passed.')
