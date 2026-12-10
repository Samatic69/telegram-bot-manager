#!/usr/bin/env bash
set -euo pipefail
tmp=$(mktemp -d)
trap 'kill "${server:-}" 2>/dev/null || true; rm -rf "$tmp"' EXIT
mkdir -p "$tmp/web" "$tmp/sessions"
cp -R . "$tmp/web/bot"
root="$tmp/web/bot"
mkdir -p "$root/tmp/cache"
printf '1.0.6-rc.5' > "$root/RELEASE"
php -d session.save_path="$tmp/sessions" -r 'session_id("paneltest");session_start();$_SESSION=["is_authenticated"=>true,"role"=>"owner","update_csrf"=>"fixture"];session_write_close();'
php -S 127.0.0.1:8127 -d session.save_path="$tmp/sessions" -t "$tmp/web" > "$tmp/php.log" 2>&1 &
server=$!
url=http://127.0.0.1:8127/bot/Settings
get(){ curl -fsS --retry 5 --retry-connrefused -b PHPSESSID=paneltest "$url/$1"; }
cache="$root/tmp/cache/github-releases-$(printf %s Samatic69/telegram-bot-manager | sha256sum | cut -d' ' -f1).json"
python3 - "$cache" <<'PY'
import json, time, sys
rows=[]
for i,v,beta in [(1,'1.1.0',False),(2,'1.0.6-rc.6',True)]:
 tag='v'+v
 asset='telegram-bot-manager-nutgram.zip'
 rows.append(dict(id=i,tag_name=tag,draft=False,prerelease=beta,published_at='2026-12-10T00:00:00Z', assets=[dict(id=i,size=100,name=asset,digest='sha256:'+'a'*64,browser_download_url='https://github.com/Samatic69/telegram-bot-manager/releases/download/'+tag+'/'+asset)]))
json.dump(dict(saved_at=int(time.time()),releases=rows),open(sys.argv[1],'w'))
PY
get 'UpdatePanel.php?channel=preview' > "$tmp/page"
grep -q 'pick=2#decision' "$tmp/page"
! grep -q 'pick=1#decision' "$tmp/page" || exit 1
get 'UpdatePanel.php?channel=stable' > "$tmp/page"
grep -q 'pick=1#decision' "$tmp/page"
get 'UpdatePanel.php?channel=preview&pick=2' > "$tmp/page"
grep -q 'id="install"' "$tmp/page"
grep -q 'انصراف از انتخاب' "$tmp/page"
get 'UpdatePanel.php?channel=stable&pick=2' > "$tmp/page"
! grep -q 'id="install"' "$tmp/page" || exit 1
get 'UpdatePanel.php' > "$tmp/page"
! grep -q 'release-choice" href' "$tmp/page" || exit 1
private="$tmp/.tbm-upgrade-$(printf %s "$root" | sha256sum | cut -c1-32)"
printf '{"phase":"apply","version":"1.0.6-rc.6","files":["a","b"],"index":1}' > "$private/state.json"
get 'UpdatePanel.php' > "$tmp/page"
grep -q '<progress' "$tmp/page"
grep -q '50٪' "$tmp/page"
! grep -q 'class="channels"' "$tmp/page" || exit 1
get 'Dashboard.php' > "$tmp/page"
grep -q 'نیمه‌تمام' "$tmp/page"
printf '{"phase":"done","version":"1.0.6-rc.6","time":1796851200}' > "$private/state.json"
get 'UpdatePanel.php' > "$tmp/page"
grep -q 'تفاوت دارد' "$tmp/page"
printf '1.0.6-rc.6' > "$root/RELEASE"
get 'UpdatePanel.php?channel=preview' > "$tmp/page"
grep -q 'با موفقیت انجام شد' "$tmp/page"
grep -q 'موجود نیست' "$tmp/page"

code=$(curl -sS -o /dev/null -w '%{http_code}' -b PHPSESSID=paneltest --data 'action=save&csrf=invalid' "$url/UpdatePanel.php")
test "$code" = 403
curl -fsS -D "$tmp/headers" -o /dev/null -b PHPSESSID=paneltest --data 'action=save&csrf=fixture' "$url/UpdatePanel.php?channel=preview"
grep -q 'tbm_update_channel=preview' "$tmp/headers"
