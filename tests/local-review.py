"""Smoke-test the installed local admin mapping and the design preview."""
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
assert 'data-rule-url=' in mapping.text and 'nova-service-example' in mapping.text
assert 'name="value"' not in mapping.text and 'data-version=' not in mapping.text
assert '/nova/mapping/draft/' not in mapping.text
public = session.get(base + "/nova-service-example", timeout=30)
public.raise_for_status()
assert "Example service description." in public.text
print("Verified the design-only editor and original storefront.")
