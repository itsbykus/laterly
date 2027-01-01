#!/usr/bin/env bash
# Container checks: bash tests/docker.sh [image]   (default: builds mektup:test)
# Uses throwaway keys and never contacts the mail service.
set -euo pipefail
cd "$(dirname "$0")/.."

IMAGE="${1:-mektup:test}"
[ $# -gt 0 ] || docker build -t "$IMAGE" .

RUN="mektup-check-$$"
VOLUME="$RUN-data"
SHARED="$RUN-shared"
LOG="$(mktemp)"
cleanup() {
    docker rm -f "$RUN-a" "$RUN-b" >/dev/null 2>&1 || true
    docker volume rm -f "$VOLUME" "$SHARED" >/dev/null 2>&1 || true
    rm -f "$LOG"
}
trap cleanup EXIT

fail() { echo "KALDI: $1"; [ ! -s "$LOG" ] || cat "$LOG"; exit 1; }
pass() { echo "geçti: $1"; }

KEY="$(openssl rand -base64 32)"
ENVIRONMENT=(
    -e APP_ENV=production -e "APP_NAME=Test" -e APP_URL=https://mektup.example.com
    -e SOURCE_URL=https://example.com/kaynak -e CONTROLLER_NAME=Test -e CONTROLLER_EMAIL=kvkk@example.com
    -e MAIL_DRIVER=http -e MAIL_FROM=mektup@example.com -e MAIL_API_KEY=sahte
    -e "ENCRYPTION_KEYS=k1:$KEY" -e ACTIVE_KEY_ID=k1 -e "HMAC_KEY=$(openssl rand -base64 32)"
    -e TRUSTED_PROXIES=172.16.0.0/12
)

wait_healthy() {
    for _ in $(seq 1 60); do
        case "$(docker inspect -f '{{.State.Health.Status}}' "$1" 2>/dev/null)" in
            healthy) return 0 ;;
            unhealthy) break ;;
        esac
        [ "$(docker inspect -f '{{.State.Running}}' "$1")" = true ] || break
        sleep 1
    done
    docker logs "$1" >"$LOG" 2>&1 || true
    fail "$1 sağlıklı duruma gelmedi"
}

# refuses "expected text" [docker run arguments...]
refuses() {
    local expected="$1"; shift
    if timeout 30 docker run --rm "$@" "$IMAGE" >"$LOG" 2>&1; then fail "başlamamalıydı: $expected"; fi
    grep -q "$expected" "$LOG" || fail "beklenen ileti yok: $expected"
    pass "başlamıyor: $expected"
}

# Adds sealed letters without going through e-mail. $1: container arguments, $2: how many
SEED='require "/app/src/bootstrap.php"; $c = Config::fromEnv(getenv()); migrate($c); $db = open_db($c->dbPath());
for ($i = 0; $i < (int) $argv[1]; $i++) { $id = new_capsule_id($db); $s = $db->prepare("INSERT INTO capsules (id, sender_email, recipient_email, body_encrypted, key_id, deliver_on, status, created_at, sealed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
foreach ([$id, "ali@example.com", "veli$i@example.com", encrypt_body($c, $id, "Merhaba $i"), $c->activeKeyId, "2034-12-31", "sealed", "2030-01-01T00:00:00Z", "2030-01-01T00:00:00Z"] as $n => $v) { $s->bindValue($n + 1, $v, $n === 3 ? PDO::PARAM_LOB : PDO::PARAM_STR); } $s->execute(); }'

echo "== Testler konteyner içinde"
docker run --rm -v "$PWD/tests:/app/tests:ro" "$IMAGE" php tests/run.php || fail "testler"

echo "== Başlangıç denetimleri"
refuses "bağlı bir kalıcı alan değil" "${ENVIRONMENT[@]}"
refuses "kalıcı bir diskte olmalı" "${ENVIRONMENT[@]}" --tmpfs /data
refuses "HMAC_KEY boş olamaz" "${ENVIRONMENT[@]}" -v "$VOLUME:/data" -e HMAC_KEY=
refuses "üretimde \"log\" olamaz" "${ENVIRONMENT[@]}" -v "$VOLUME:/data" -e MAIL_DRIVER=log

echo "== Kalıcılık ve görevler"
docker run -d --name "$RUN-a" "${ENVIRONMENT[@]}" -v "$VOLUME:/data" "$IMAGE" >/dev/null
wait_healthy "$RUN-a"
docker exec "$RUN-a" php -r "$SEED" 3
[ "$(docker exec "$RUN-a" id -un)" = www-data ] || fail "konteyner www-data değil"
for job in send maintain backup restore-check; do
    docker exec "$RUN-a" php "/app/bin/$job.php" >"$LOG" 2>&1 || fail "$job.php"
done
grep -q "3 mektup açıldı" "$LOG" || fail "yedek okunamadı"
[ -z "$(docker exec "$RUN-a" find /data ! -user www-data)" ] || fail "/data içinde www-data'ya ait olmayan dosya var"
docker exec "$RUN-a" curl -fsS "http://127.0.0.1:8080/api.php?action=health" >/dev/null || fail "görevlerden sonra site yazamıyor"
pass "görevlerden sonra site veritabanına yazıyor"

HEADERS="$(docker exec "$RUN-a" curl -fsSI http://127.0.0.1:8080/)"
for header in "Content-Security-Policy: default-src 'none'" "X-Content-Type-Options: nosniff" "Referrer-Policy: no-referrer" "X-Frame-Options: DENY"; do
    grep -qi "$header" <<<"$HEADERS" || fail "başlık yok: $header"
done
docker exec "$RUN-a" curl -sS -o /dev/null "http://127.0.0.1:8080/api.php?action=block&token=gizlijeton"
for path in /src/config.php /../src/config.php /.env /bin/send.php; do
    [ "$(docker exec "$RUN-a" curl -s --path-as-is -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080$path")" -ge 400 ] || fail "web'den açık: $path"
done
docker exec "$RUN-a" curl -fsSI http://127.0.0.1:8080/fonts/besley-latin.woff2 | grep -qi 'content-type: font/woff2' || fail "yazı tipi sunulmuyor"
docker exec "$RUN-a" curl -s http://127.0.0.1:8080/yok | grep -q 'Bu adreste bir sayfa yok' || fail "404 sayfası yok"
docker logs "$RUN-a" >"$LOG" 2>&1
if grep -q gizlijeton "$LOG"; then fail "sorgu parametresi loglandı"; fi
pass "güvenlik başlıkları, web kökü ve loglar"

SECONDS=0
docker stop -t 20 "$RUN-a" >/dev/null
[ "$SECONDS" -lt 15 ] || fail "kapanma sinyali Apache'ye ulaşmadı"
docker rm "$RUN-a" >/dev/null
docker run -d --name "$RUN-a" "${ENVIRONMENT[@]}" -v "$VOLUME:/data" "$IMAGE" >/dev/null
wait_healthy "$RUN-a"
docker exec "$RUN-a" php /app/bin/backup.php >/dev/null
docker exec "$RUN-a" php /app/bin/restore-check.php >"$LOG" 2>&1 || fail "yeniden kurulumdan sonra mektuplar okunamadı"
grep -q "3 mektup açıldı" "$LOG" || fail "mektup sayısı değişti"
pass "konteyner yeniden kurulunca mektuplar duruyor"
refuses "Anahtar veritabanıyla uyuşmuyor" "${ENVIRONMENT[@]}" -v "$VOLUME:/data" -e "ENCRYPTION_KEYS=k1:$(openssl rand -base64 32)"

echo "== Aynı volume, iki konteyner"
LOCAL=("${ENVIRONMENT[@]}" -e APP_ENV=local -e MAIL_DRIVER=log -v "$SHARED:/data" -v "$PWD/tests:/app/tests:ro")
docker rm -f "$RUN-a" >/dev/null
docker run -d --name "$RUN-a" "${LOCAL[@]}" "$IMAGE" >/dev/null
docker run -d --name "$RUN-b" "${LOCAL[@]}" "$IMAGE" >/dev/null
wait_healthy "$RUN-a"
wait_healthy "$RUN-b"
pass "eşzamanlı migration"
docker exec "$RUN-a" php -r "$SEED" 20
docker exec "$RUN-a" php tests/run.php --worker claim & FIRST=$!
docker exec "$RUN-b" php tests/run.php --worker claim & SECOND=$!
wait "$FIRST" || fail "birinci teslimat"
wait "$SECOND" || fail "ikinci teslimat"
COUNT="$(docker exec "$RUN-a" sh -c 'ls /data/dev-mail/*.txt | wc -l')"
[ "$COUNT" -eq 20 ] || fail "20 mektup için $COUNT gönderim"
pass "eşzamanlı teslimat çift gönderim yapmıyor"

echo "== İmaj içeriği"
FOUND="$(docker run --rm --entrypoint find "$IMAGE" /app /data \( -name '.env*' -o -name '*.sqlite*' -o -name '*.log' -o -name tests \) )"
[ -z "$FOUND" ] || fail "imajda olmaması gereken dosya: $FOUND"
{ docker history --no-trunc --format '{{.CreatedBy}}' "$IMAGE"; docker inspect -f '{{json .Config.Env}}' "$IMAGE"; } >"$LOG"
if grep -E 'ENCRYPTION_KEYS|HMAC_KEY|MAIL_API_KEY' "$LOG"; then fail "imaj katmanında gizli değişken"; fi
[ "$(docker inspect -f '{{json .Config.Volumes}}' "$IMAGE")" = null ] || fail "imajda VOLUME var"
pass "imajda gizli değer, .env veya veritabanı yok"

: >"$LOG"
echo "Tüm konteyner denetimleri geçti."
