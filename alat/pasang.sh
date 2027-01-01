#!/usr/bin/env bash
# Pasang atau perbarui kasir Aviva di VPS Ubuntu/Debian. Aman dijalankan ulang.
#   bash pasang.sh kasir.namadomain.com
set -euo pipefail
umask 022 # aplikasi harus bisa dibaca www-data

utama() {
DOMAIN="${1:-}"
KODE=/opt/aviva
DATA=/var/lib/aviva
CADANGAN=/var/backups/aviva
REPO=https://github.com/cupukeparat/aviva.git
SITUS=/etc/nginx/sites-available/aviva

henti() { echo; echo "BERHENTI: $*" >&2; exit 1; }
langkah() { echo; echo "== $*"; }

[ "$(id -u)" = 0 ] || henti "jalankan sebagai root."
[[ "$DOMAIN" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || henti "tulis nama domain dengan huruf kecil, contoh: bash pasang.sh kasir.namadomain.com"
command -v apt-get >/dev/null || henti "skrip ini hanya untuk Ubuntu atau Debian."
getent ahostsv4 "$DOMAIN" >/dev/null || henti "domain $DOMAIN belum mengarah ke mana pun. Buat A record ke IP VPS ini, tunggu beberapa menit, lalu ulangi."
command -v ss >/dev/null || { apt-get update -q; apt-get install -yq iproute2; }
# Jangan mengganggu web server lain yang sudah memakai VPS ini.
if ss -ltnpH '( sport = :80 or sport = :443 )' | grep -v '"nginx"' | grep -q .; then
  henti "port 80 atau 443 sudah dipakai program lain (misalnya Apache atau panel). Tidak ada yang diubah."
fi
if [ -e "$SITUS" ] && ! grep -q "server_name $DOMAIN;" "$SITUS"; then henti "aplikasi sudah terpasang dengan domain lain. Periksa $SITUS."; fi
if grep -rlsE "server_name[^;]*[[:space:]]$DOMAIN[[:space:];]" /etc/nginx/sites-enabled /etc/nginx/conf.d 2>/dev/null | grep -v '/aviva$' | grep -q .; then
  henti "domain $DOMAIN sudah dipakai situs lain di VPS ini."
fi

langkah "Memasang program yang dibutuhkan"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq nginx php-fpm php-sqlite3 php-mbstring php-xml php-zip sqlite3 git cron certbot python3-certbot-nginx
PHPV=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
php -r 'exit(PHP_VERSION_ID>=80100?0:1);' || henti "PHP $PHPV terlalu lama. Pakai Ubuntu 22.04 atau lebih baru."
SOKET="/run/php/php$PHPV-fpm.sock"

langkah "Mengambil aplikasi"
if [ -d "$KODE/.git" ]; then git -C "$KODE" pull --ff-only; else git clone -q "$REPO" "$KODE"; fi
install -d -m 750 -o www-data -g www-data "$DATA"
install -d -m 700 "$CADANGAN"

if [ ! -e "$SITUS" ]; then
  langkah "Menyiapkan situs $DOMAIN"
  cat > "$SITUS" <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    root $KODE/public;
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
        fastcgi_pass unix:$SOKET;
    }
    location ~ \.php\$ { deny all; }
}
NGINX
  ln -s "$SITUS" /etc/nginx/sites-enabled/aviva
fi
nginx -t || henti "pengaturan nginx bermasalah. Situs belum diaktifkan."
systemctl enable --now "php$PHPV-fpm" nginx cron
if command -v ufw >/dev/null && ufw status | grep -q '^Status: active'; then ufw allow 'Nginx Full'; fi

langkah "Membuat akun admin"
# Dibuat sebelum situs dibuka, supaya orang lain tidak bisa mendahului.
runuser -u www-data -- env AVIVA_DATA="$DATA" php "$KODE/alat/buat-admin.php" | tee /root/aviva-admin.txt.baru
if grep -q 'Kata sandi' /root/aviva-admin.txt.baru; then mv /root/aviva-admin.txt.baru /root/aviva-admin.txt; chmod 600 /root/aviva-admin.txt; else rm -f /root/aviva-admin.txt.baru; fi

langkah "Cadangan otomatis setiap malam"
cat > /etc/cron.daily/aviva-cadangan <<CRON
#!/bin/sh
# Simpan cadangan harian selama 30 hari.
umask 077
sqlite3 $DATA/aviva.sqlite ".backup '$CADANGAN/aviva-\$(date +%F).sqlite'" && find $CADANGAN -name 'aviva-*.sqlite' -mtime +30 -delete
CRON
chmod 755 /etc/cron.daily/aviva-cadangan
/etc/cron.daily/aviva-cadangan

systemctl reload nginx
langkah "Memasang HTTPS"
certbot --nginx -d "$DOMAIN" --redirect --non-interactive --agree-tos --register-unsafely-without-email --keep-until-expiring \
  || henti "HTTPS gagal dipasang. Biasanya karena domain belum mengarah ke IP VPS ini. Perbaiki lalu jalankan perintah yang sama lagi, dan jangan masuk ke aplikasi sebelum HTTPS aktif."

echo; echo "SELESAI. Buka https://$DOMAIN"
if [ -e /root/aviva-admin.txt ]; then cat /root/aviva-admin.txt; echo "(tersimpan di /root/aviva-admin.txt)"; fi
}
utama "$@"
