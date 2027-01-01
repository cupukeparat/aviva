#!/usr/bin/env bash
# Buka kasir lewat https://<IP VPS>, tanpa domain. Jalankan setelah pasang.sh. Aman dijalankan ulang.
#   bash https-ip.sh 203.0.113.10
# Sertifikat untuk alamat IP hanya berlaku sekitar 6 hari, jadi diperpanjang otomatis tiap 6 jam bila perlu.
# Untuk mencabut: hapus /etc/nginx/sites-enabled/aviva-ip dan /etc/cron.d/aviva-https-ip, lalu muat ulang nginx.
set -euo pipefail
umask 022

utama() {
IP="${1:-}"
SITUS=/etc/nginx/sites-available/aviva-ip
ASAL=/etc/nginx/sites-available/aviva
TANTANGAN=/var/www/aviva-acme
CERTBOT=/opt/certbot-ip/bin/certbot
SERT=/etc/letsencrypt-ip/live/aviva-ip
# Folder terpisah: Certbot bawaan Ubuntu terlalu lama untuk sertifikat IP dan tidak boleh ikut mengurusnya.
OPSI=(--config-dir /etc/letsencrypt-ip --work-dir /var/lib/letsencrypt-ip --logs-dir /var/log/letsencrypt-ip)

henti() { echo; echo "BERHENTI: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || henti "jalankan sebagai root."
[[ "$IP" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || henti "tulis alamat IP VPS, contoh: bash https-ip.sh 203.0.113.10"
[ -e "$ASAL" ] || henti "jalankan pasang.sh dulu."
SOKET=$(grep -om1 'unix:[^;]*' "$ASAL")
DATA=$(awk '$2=="AVIVA_DATA"{gsub(";","",$3); print $3; exit}' "$ASAL")
[ -n "$DATA" ] || henti "lokasi data tidak ditemukan di $ASAL."

export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq python3-venv
[ -x "$CERTBOT" ] || { python3 -m venv /opt/certbot-ip; /opt/certbot-ip/bin/pip -q install 'certbot>=5.4'; }
mkdir -p "$TANTANGAN"

situs_http() {
  cat <<NGINX
server {
    listen 80;
    server_name $IP;
    location /.well-known/acme-challenge/ { root $TANTANGAN; }
    location / { return 301 https://$IP\$request_uri; }
}
NGINX
}
# default_server: browser tidak mengirim nama situs saat membuka alamat IP.
situs_https() {
  cat <<NGINX
server {
    listen 443 ssl default_server;
    server_name $IP;
    ssl_certificate $SERT/fullchain.pem;
    ssl_certificate_key $SERT/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    root /opt/aviva/public;
    index index.html;
    client_max_body_size 40m;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Cache-Control no-cache;

    location / { try_files \$uri \$uri/ =404; }
    location ~ /\. { deny all; }
    location = /api.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root/api.php;
        fastcgi_param AVIVA_DATA $DATA;
        fastcgi_param PHP_VALUE "upload_max_filesize=20M
post_max_size=40M
memory_limit=256M";
        fastcgi_pass $SOKET;
    }
    location ~ \.php\$ { deny all; }
}
NGINX
}
aktifkan() { ln -sfn "$SITUS" /etc/nginx/sites-enabled/aviva-ip; nginx -t && systemctl reload nginx; }
gagal() { rm -f /etc/nginx/sites-enabled/aviva-ip; systemctl reload nginx || true; henti "$* Situs lain tidak diubah."; }

if [ ! -e "$SERT/fullchain.pem" ]; then
  situs_http > "$SITUS"
  aktifkan || gagal "pengaturan nginx bermasalah."
  MINTA=("$CERTBOT" certonly "${OPSI[@]}" --webroot -w "$TANTANGAN" --ip-address "$IP" --cert-name aviva-ip
    --required-profile shortlived --non-interactive --agree-tos --register-unsafely-without-email)
  "${MINTA[@]}" --dry-run || gagal "uji coba sertifikat gagal."
  "${MINTA[@]}" || gagal "sertifikat gagal diterbitkan."
fi
{ situs_http; situs_https; } > "$SITUS"
aktifkan || gagal "pengaturan nginx bermasalah."

cat > /etc/cron.d/aviva-https-ip <<CRON
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
17 */6 * * * root $CERTBOT renew ${OPSI[*]} --quiet --deploy-hook "systemctl reload nginx"
CRON
chmod 644 /etc/cron.d/aviva-https-ip
echo; echo "SELESAI. Buka https://$IP"
}
utama "$@"
