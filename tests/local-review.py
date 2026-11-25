"""Smoke-test the installed local admin mapping and a disabled CMS-page copy."""
import html
import re
from pathlib import Path

import requests

base = "http://127.0.0.1:18753"
session = requests.Session()
session.trust_env = False
password = (Path(__file__).resolve().parents[1] / ".local/editor-password.txt").read_text().strip()


def form_key(response):
    response.raise_for_status()
    return re.search(r'name="form_key"[^>]*value="([^"]+)', response.text)[1]


login = session.get(base + "/admin_nova", timeout=30)
dashboard = session.post(login.url, data={
    "form_key": form_key(login), "login[username]": "editor", "login[password]": password,
}, timeout=30)
dashboard.raise_for_status()
mapping_url = next(html.unescape(url) for url in re.findall('href="([^"]+)', dashboard.text) if "/nova/mapping/" in url)
mapping = session.get(mapping_url, timeout=30)
mapping.raise_for_status()
submit_url = html.unescape(re.search(r'<form method="post"[^>]* action="([^"]+/nova/mapping/draft/[^"]*)', mapping.text)[1])
page_id = re.search(r'<option value="(\d+)"[^>]*>Service example \(nova-service-example\)', mapping.text)[1]
draft = session.post(submit_url, data={
    "form_key": form_key(mapping), "page_id": page_id, "field": "content_heading", "value": "Local mapped draft check",
}, timeout=30)
draft.raise_for_status()
assert "/cms/page/edit/" in draft.url and "Local mapped draft check" in draft.text
public = session.get(base + "/nova-service-example", timeout=30)
public.raise_for_status()
assert "Local mapped draft check" not in public.text and "Example service description." in public.text
print("Verified native review copy and original storefront.")
