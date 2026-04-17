# 09 — Deployment Guide

> **Purpose**: Step-by-step instructions for installing the Virtualmin plugin, Laravel dashboard with its own Nginx + SSL, and Supervisor-managed processes.

---

## Prerequisites

| Requirement | Minimum | Recommended |
|-------------|---------|-------------|
| **OS** | Ubuntu 22.04 / AlmaLinux 9 | Ubuntu 24.04 LTS |
| **RAM** | 2 GB | 4 GB+ |
| **Disk** | 20 GB | 50 GB+ |
| **Virtualmin** | 7.x | Latest GPL or Pro |
| **PHP** | 8.2 | 8.3 |
| **Composer** | 2.x | Latest |
| **Node.js** | 18.x | 20.x LTS |
| **Nginx** | Any | Latest stable |
| **Supervisor** | 4.x | Latest |

### Virtualmin Must Be Installed First

```bash
wget https://software.virtualmin.com/gpl/scripts/virtualmin-install.sh
chmod +x virtualmin-install.sh
sudo ./virtualmin-install.sh
```

---

## Phase 1: Install the Virtualmin Plugin

### Step 1.1: Determine Webmin Root

```bash
# RHEL/CentOS/AlmaLinux/Rocky:
WEBMIN_ROOT="/usr/libexec/webmin"

# Debian/Ubuntu:
WEBMIN_ROOT="/usr/share/webmin"

# Verify:
ls $WEBMIN_ROOT/virtual-server/
```

### Step 1.2: Create Plugin Directory & Copy Files

```bash
sudo mkdir -p $WEBMIN_ROOT/virtualmin-microweber/{scripts,help,lang,images}

# Copy plugin files from repository
sudo cp plugin/module.info                      $WEBMIN_ROOT/virtualmin-microweber/
sudo cp plugin/virtual_feature.pl               $WEBMIN_ROOT/virtualmin-microweber/
sudo cp plugin/virtualmin-microweber-lib.pl     $WEBMIN_ROOT/virtualmin-microweber/
sudo cp plugin/index.cgi                        $WEBMIN_ROOT/virtualmin-microweber/
sudo cp plugin/config                           $WEBMIN_ROOT/virtualmin-microweber/
sudo cp plugin/config.info                      $WEBMIN_ROOT/virtualmin-microweber/
sudo cp plugin/scripts/*.sh                     $WEBMIN_ROOT/virtualmin-microweber/scripts/
sudo cp plugin/lang/en                          $WEBMIN_ROOT/virtualmin-microweber/lang/
sudo cp plugin/help/intro.html                  $WEBMIN_ROOT/virtualmin-microweber/help/

# Set permissions
sudo chmod 755 $WEBMIN_ROOT/virtualmin-microweber/*.cgi
sudo chmod 755 $WEBMIN_ROOT/virtualmin-microweber/scripts/*.sh
sudo chmod 644 $WEBMIN_ROOT/virtualmin-microweber/*.pl
sudo chmod 644 $WEBMIN_ROOT/virtualmin-microweber/module.info

# Restart Webmin to pick up the new module
sudo systemctl restart webmin
```

### Step 1.3: Enable Feature in Virtualmin

1. Go to `https://your-server:10000`
2. **System Settings → Features and Plugins**
3. Check **"Microweber CMS Manager"** → **Save**

---

## Phase 2: Install Nginx (Dashboard Web Server)

> [!CAUTION]
> **Virtualmin's Apache is already listening on ports 80 and 443.**
> Nginx must **NEVER** bind to port 80 or 443 — it will crash Apache and take down all hosted domains.
> Our Nginx is configured to listen **only on port 8443** for the Microweber dashboard.

### Step 2.1: Install Nginx

```bash
# Ubuntu/Debian:
sudo apt update
sudo apt install -y nginx

# AlmaLinux/Rocky:
sudo dnf install -y nginx
```

### Step 2.2: Disable Nginx Default Site (CRITICAL)

Nginx ships with a default site that listens on port 80. **This MUST be removed** or Apache will fail.

```bash
# ---- Ubuntu/Debian ----
# Remove default site symlink
sudo rm -f /etc/nginx/sites-enabled/default

# ---- AlmaLinux/Rocky ----
# Comment out or remove the default server block in nginx.conf
sudo sed -i '/listen.*80/d' /etc/nginx/nginx.conf
# Or remove the default.conf entirely:
sudo rm -f /etc/nginx/conf.d/default.conf
```

Also edit `/etc/nginx/nginx.conf` to remove any top-level `server {}` block that listens on 80:

```bash
# Check if the main nginx.conf has a default server block
sudo grep -n 'listen.*80' /etc/nginx/nginx.conf

# If it does, remove/comment out the entire server {} block.
# On many distros, the nginx.conf includes a default server —
# either delete it or ensure it's gone:
sudo nano /etc/nginx/nginx.conf
# Remove or comment out any server { listen 80 ... } blocks
```

Verify Nginx has NO listeners before starting:

```bash
# Verify no port 80/443 conflict — this should return NOTHING for nginx
sudo nginx -t
sudo systemctl start nginx

# Confirm Nginx is NOT on 80 or 443:
sudo ss -tlnp | grep nginx
# Expected: ONLY port 8443 (after site config is added below)
# If you see :80 or :443 here, STOP and fix the config before proceeding.

# Confirm Apache is still fine on 80/443:
sudo ss -tlnp | grep -E ':80|:443'
# Should show apache2/httpd
```

```bash
# Enable and start Nginx
sudo systemctl enable nginx
sudo systemctl start nginx
```

### Step 2.3: Generate Self-Signed SSL Certificate

For production, replace with Let's Encrypt later.

```bash
# Create SSL directory
sudo mkdir -p /etc/nginx/ssl/microweber-virtualmin-plugin

# Generate self-signed certificate (valid for 10 years)
sudo openssl req -x509 -nodes -days 3650 \
    -newkey rsa:2048 \
    -keyout /etc/nginx/ssl/microweber-virtualmin-plugin/server.key \
    -out /etc/nginx/ssl/microweber-virtualmin-plugin/server.crt \
    -subj "/C=US/ST=State/L=City/O=Microweber/CN=$(hostname -f)"

# Set permissions
sudo chmod 600 /etc/nginx/ssl/microweber-virtualmin-plugin/server.key
sudo chmod 644 /etc/nginx/ssl/microweber-virtualmin-plugin/server.crt
```

### Step 2.4: (Optional) Let's Encrypt SSL via Virtualmin

Instead of installing standalone certbot, let Virtualmin handle the certificate generation and renewal.

1. In Virtualmin, create a Virtual Server for your dashboard domain (e.g., `control.yourdomain.com`) with the **"Apache SSL website"** feature enabled.
2. Go to **Server Configuration → SSL Certificate → Let's Encrypt** and request a certificate. Virtualmin will use its Apache integration to automatically validate it.
3. Once generated, point Nginx to Virtualmin's managed certificates for that domain:

Certificate files will be managed by Virtualmin at:
- **Cert**: `/home/control/ssl.cert`
- **Key**: `/home/control/ssl.key`
*(Replace `control` with the actual username Virtualmin configured for the domain)*

### Step 2.5: Configure Nginx Site

> [!IMPORTANT]
> This config listens **only on port 8443**. There is no port 80/443 listener.
> This is intentional — Apache handles all HTTP/HTTPS traffic for domains.

```bash
sudo tee /etc/nginx/sites-available/microweber-dashboard << 'NGINX_CONF'
server {
    listen 8443 ssl http2;
    listen [::]:8443 ssl http2;

    server_name _;

    # SSL Configuration
    # Option A: Self-signed (default)
    ssl_certificate     /etc/nginx/ssl/microweber-virtualmin-plugin/server.crt;
    ssl_certificate_key /etc/nginx/ssl/microweber-virtualmin-plugin/server.key;

    # Option B: Let's Encrypt via Virtualmin (replace 'control' with Virtualmin domain user)
    # ssl_certificate     /home/control/ssl.cert;
    # ssl_certificate_key /home/control/ssl.key;

    # SSL hardening
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384;
    ssl_prefer_server_ciphers on;
    ssl_session_cache shared:SSL:10m;
    ssl_session_timeout 10m;

    # Document root
    root /usr/share/microweber/virtualmin-plugin/public;
    index index.php;

    # Security headers
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-XSS-Protection "1; mode=block" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    # Access log
    access_log /var/log/nginx/microweber-dashboard-access.log;
    error_log  /var/log/nginx/microweber-dashboard-error.log;

    # Max upload size
    client_max_body_size 256M;

    # Laravel routing
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # PHP-FPM processing
    location ~ \.php$ {
        fastcgi_pass unix:/run/php/microweber-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_buffering off;
        fastcgi_read_timeout 300;
    }

    # Deny .dotfiles (except .well-known)
    location ~ /\.(?!well-known).* {
        deny all;
    }

    # Cache static assets
    location ~* \.(js|css|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot)$ {
        expires 30d;
        add_header Cache-Control "public, immutable";
    }
}
NGINX_CONF
```

### Step 2.6: Enable the Site

```bash
# Ubuntu/Debian (sites-enabled pattern):
sudo ln -sf /etc/nginx/sites-available/microweber-dashboard /etc/nginx/sites-enabled/

# AlmaLinux/Rocky (include in main config):
# Add to /etc/nginx/nginx.conf inside http {} block:
#   include /etc/nginx/sites-available/microweber-dashboard;

# Test config
sudo nginx -t

# Reload
sudo systemctl reload nginx
```

### Step 2.7: Verify No Port Conflict

```bash
# Confirm port ownership — this is the most important check:
sudo ss -tlnp | grep -E ':80|:443|:8443|:10000'

# Expected output (example):
# LISTEN  0  511  *:80      *:*  users:(("apache2",...))     ← Apache (Virtualmin)
# LISTEN  0  511  *:443     *:*  users:(("apache2",...))     ← Apache (Virtualmin)
# LISTEN  0  511  *:8443    *:*  users:(("nginx",...))       ← Nginx (our dashboard)
# LISTEN  0  128  *:10000   *:*  users:(("miniserv.pl",...)) ← Webmin/Virtualmin

# ❌ If nginx appears on :80 or :443, STOP and re-check Step 2.2
```

### Step 2.8: Open Firewall Port

```bash
# UFW (Ubuntu):
sudo ufw allow 8443/tcp

# firewalld (AlmaLinux/Rocky):
sudo firewall-cmd --permanent --add-port=8443/tcp
sudo firewall-cmd --reload
```

---

## Phase 3: Install PHP-FPM for Dashboard

### Step 3.1: Install PHP-FPM

```bash
# Ubuntu/Debian:
sudo apt install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring \
    php8.3-xml php8.3-curl php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath

# AlmaLinux/Rocky:
sudo dnf install -y php-fpm php-cli php-pdo php-mysqlnd php-mbstring \
    php-xml php-curl php-zip php-gd php-intl php-bcmath
```

### Step 3.2: Create Dedicated PHP-FPM Pool

```bash
sudo tee /etc/php/8.3/fpm/pool.d/microweber-dashboard.conf << 'FPM_CONF'
[microweber-dashboard]
; Run as root (required for Virtualmin CLI access)
user = root
group = root

; Socket
listen = /run/php/microweber-fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

; Process management
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500

; Timeouts
request_terminate_timeout = 300

; Environment
env[PATH] = /usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

; PHP settings
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 256M
php_admin_value[post_max_size] = 256M
php_admin_value[open_basedir] = /usr/share/microweber:/tmp:/usr/bin:/usr/local/bin
php_admin_value[error_log] = /usr/share/microweber/virtualmin-plugin/storage/logs/php-fpm.log
FPM_CONF
```

### Step 3.3: Restart PHP-FPM

```bash
sudo systemctl restart php8.3-fpm
sudo systemctl enable php8.3-fpm
```

---

## Phase 4: Install the Laravel Dashboard

### Step 4.1: Create Directory Structure

```bash
sudo mkdir -p /usr/share/microweber/virtualmin-plugin
sudo mkdir -p /usr/share/microweber/latest
```

### Step 4.2: Create Dedicated MySQL Database

The local dashboard requires a dedicated MySQL database, independent of any user domain.
Since you are running on Virtualmin, `mysql` CLI root access is available.

```bash
# Generate a secure random password
MW_DB_PASS=$(openssl rand -base64 24)
echo "Generated DB Password: $MW_DB_PASS"

# Create the dedicated user and database
mysql -e "CREATE DATABASE IF NOT EXISTS microweber_manager;"
mysql -e "CREATE USER IF NOT EXISTS 'microweber_plugin'@'127.0.0.1' IDENTIFIED BY '$MW_DB_PASS';"
mysql -e "GRANT ALL PRIVILEGES ON microweber_manager.* TO 'microweber_plugin'@'127.0.0.1';"
mysql -e "FLUSH PRIVILEGES;"
```

### Step 4.3: Deploy Application

```bash
# Clone or copy the repository
cd /usr/share/microweber/virtualmin-plugin

# Option A: Git clone
sudo git clone https://github.com/your-org/virtualmin-microweber-dashboard.git .

# Option B: Copy from local
sudo cp -r /path/to/project/* .
sudo cp -r /path/to/project/.* . 2>/dev/null || true

# Install PHP dependencies
sudo composer install --no-dev --optimize-autoloader --no-interaction

# Install Node dependencies & build assets
sudo npm install
sudo npm run build

# Configure environment
sudo cp .env.example .env
sudo php artisan key:generate

# Edit .env with proper values (ensure MySQL credentials match Step 4.2)
sudo nano .env
```

### Step 4.4: Run Migrations

```bash
cd /usr/share/microweber/virtualmin-plugin
sudo php artisan migrate --force
```

### Step 4.5: Create Admin User

```bash
sudo php artisan make:filament-user
# Enter admin credentials when prompted
```

### Step 4.6: Set Permissions

```bash
sudo chown -R root:root /usr/share/microweber/virtualmin-plugin
sudo chmod -R 755 /usr/share/microweber/virtualmin-plugin
sudo chmod -R 775 /usr/share/microweber/virtualmin-plugin/storage
sudo chmod -R 775 /usr/share/microweber/virtualmin-plugin/bootstrap/cache

# Nginx needs to read the socket (www-data)
# PHP-FPM pool runs as root but listen socket is owned by www-data
```

### Step 4.7: Optimize Laravel

```bash
cd /usr/share/microweber/virtualmin-plugin
sudo php artisan config:cache
sudo php artisan route:cache
sudo php artisan view:cache
sudo php artisan icons:cache
```

---

## Phase 5: Configure Supervisor

### Step 5.1: Install Supervisor

```bash
# Ubuntu/Debian:
sudo apt install -y supervisor

# AlmaLinux/Rocky:
sudo dnf install -y supervisor

sudo systemctl enable supervisor
sudo systemctl start supervisor
```

### Step 5.2: Create Supervisor Configuration

```bash
sudo tee /etc/supervisor/conf.d/microweber-dashboard.conf << 'SUPERVISOR_CONF'
; ==========================================================
; Queue Worker — processes background jobs
; (MW download, installation commands, whitelabel, env vars)
; ==========================================================
[program:mw-queue-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /usr/share/microweber/virtualmin-plugin/artisan queue:work database --sleep=3 --tries=3 --max-time=3600 --timeout=300
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=root
numprocs=2
redirect_stderr=true
stdout_logfile=/usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
stopwaitsecs=3600

; ==========================================================
; Scheduler — runs Laravel scheduled tasks every minute
; ==========================================================
[program:mw-scheduler]
process_name=%(program_name)s
command=/bin/bash -c "while true; do php /usr/share/microweber/virtualmin-plugin/artisan schedule:run --verbose --no-interaction >> /dev/null 2>&1; sleep 60; done"
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=root
numprocs=1
redirect_stderr=true
stdout_logfile=/usr/share/microweber/virtualmin-plugin/storage/logs/scheduler.log
stdout_logfile_maxbytes=5MB
stdout_logfile_backups=3

; ==========================================================
; Group — manage all Microweber processes together
; ==========================================================
[group:microweber]
programs=mw-queue-worker,mw-scheduler
priority=999
SUPERVISOR_CONF
```

### Step 5.3: Start Supervisor Processes

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start microweber:*

# Verify all processes running
sudo supervisorctl status
```

Expected output:
```
microweber:mw-queue-worker_00   RUNNING   pid 12345, uptime 0:00:05
microweber:mw-queue-worker_01   RUNNING   pid 12346, uptime 0:00:05
microweber:mw-scheduler         RUNNING   pid 12347, uptime 0:00:05
```

### Step 5.4: Supervisor Management Commands

```bash
# View status
sudo supervisorctl status microweber:*

# Restart all
sudo supervisorctl restart microweber:*

# Restart just queue workers
sudo supervisorctl restart microweber:mw-queue-worker_00 microweber:mw-queue-worker_01

# Stop all
sudo supervisorctl stop microweber:*

# View logs
sudo tail -f /usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log
sudo tail -f /usr/share/microweber/virtualmin-plugin/storage/logs/scheduler.log
```

---

## Phase 6: Download Microweber Shared Files

### Step 6.1: Create Shared Directory

```bash
sudo mkdir -p /usr/share/microweber/latest
```

### Step 6.2: Download via Dashboard

1. Open `https://your-server-ip:8443/admin` (accept self-signed cert warning)
2. Navigate to **Microweber Management → Version**
3. Click **"Check for Updates"** / **"Download"**

OR via CLI:

```bash
cd /usr/share/microweber/virtualmin-plugin
sudo php artisan microweber:download
```

### Step 6.3: Verify

```bash
ls -la /usr/share/microweber/latest/
# Should contain artisan, composer.json, config/, public/, src/, vendor/
```

---

## Phase 7: Test the Complete Flow

### Test 1: Access Dashboard

```bash
curl -k https://localhost:8443
# Should return HTML (the Filament login page)
```

Open browser: `https://your-server-ip:8443/admin`

### Test 2: Create Domain with Microweber

```bash
# Via Virtualmin CLI (as root):
virtualmin create-domain \
    --domain test.example.com \
    --pass "TestPass123!" \
    --plan "Default Plan" \
    --features-from-plan
```

Check:
- [ ] Domain created: `ls /home/test/`
- [ ] MW installed: `ls /home/test/microweber/config/microweber.php`
- [ ] Symlink: `ls -la /home/test/public_html` → points to `microweber/public`
- [ ] Dashboard shows installation in Filament list

### Test 3: Delete Domain

```bash
virtualmin delete-domain --domain test.example.com
```

Check:
- [ ] Files removed: `ls /home/test/` → not found
- [ ] Dashboard record removed

---

## Quick Reference: File Locations

| Component | Path |
|-----------|------|
| **Virtualmin Plugin** | `/usr/libexec/webmin/virtualmin-microweber/` or `/usr/share/webmin/virtualmin-microweber/` |
| **Laravel Dashboard** | `/usr/share/microweber/virtualmin-plugin/` |
| **Dashboard Database** | Dedicated MySQL: `microweber_manager` |
| **Dashboard .env** | `/usr/share/microweber/virtualmin-plugin/.env` |
| **Shared Microweber** | `/usr/share/microweber/latest/` |
| **MW Installations** | `/home/{domain_user}/microweber/` |
| **Nginx Config** | `/etc/nginx/sites-available/microweber-dashboard` |
| **Nginx SSL Certs** | `/etc/nginx/ssl/microweber-virtualmin-plugin/` |
| **Nginx Access Log** | `/var/log/nginx/microweber-dashboard-access.log` |
| **Nginx Error Log** | `/var/log/nginx/microweber-dashboard-error.log` |
| **PHP-FPM Pool** | `/etc/php/8.3/fpm/pool.d/microweber-dashboard.conf` |
| **PHP-FPM Socket** | `/run/php/microweber-fpm.sock` |
| **Supervisor Config** | `/etc/supervisor/conf.d/microweber-dashboard.conf` |
| **Queue Worker Log** | `/usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log` |
| **Scheduler Log** | `/usr/share/microweber/virtualmin-plugin/storage/logs/scheduler.log` |
| **Laravel Log** | `/usr/share/microweber/virtualmin-plugin/storage/logs/laravel.log` |
| **PHP-FPM Error Log** | `/usr/share/microweber/virtualmin-plugin/storage/logs/php-fpm.log` |
| **Plugin Config** | `/etc/webmin/virtualmin-microweber/config` |

---

## Quick Reference: Ports

> [!WARNING]
> Nginx must **ONLY** listen on 8443. Ports 80 and 443 belong to Apache (Virtualmin).
> If Nginx takes over port 80/443, all hosted domains will go down.

| Port | Service | Owner | Notes |
|------|---------|-------|-------|
| **80** | Apache | **Virtualmin** | ⛔ NEVER use for Nginx |
| **443** | Apache | **Virtualmin** | ⛔ NEVER use for Nginx |
| **8443** | Nginx | **Our dashboard** | ✅ Dashboard HTTPS |
| **10000** | miniserv.pl | **Webmin** | Virtualmin admin panel |

---

## Quick Reference: Services to Manage

```bash
# Nginx (dashboard web server)
sudo systemctl status nginx
sudo systemctl restart nginx
sudo nginx -t

# PHP-FPM (dashboard PHP processing)
sudo systemctl status php8.3-fpm
sudo systemctl restart php8.3-fpm

# Supervisor (queue workers + scheduler)
sudo supervisorctl status microweber:*
sudo supervisorctl restart microweber:*

# Webmin (Virtualmin)
sudo systemctl status webmin
sudo systemctl restart webmin
```

---

## Automated Install Script (All-in-One)

```bash
#!/bin/bash
# install-microweber-manager.sh
# Run as root on a Virtualmin server

set -e

echo "=== Microweber Manager Installer ==="
echo ""

# ---- Phase 1: Install system packages ----
echo "[1/9] Installing system packages..."
apt update -y
apt install -y nginx supervisor php8.3-fpm php8.3-cli php8.3-mysql \
    php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-gd \
    php8.3-intl php8.3-bcmath composer nodejs npm git

# ---- CRITICAL: Remove Nginx default site (port 80 belongs to Apache!) ----
echo "[2/8] Disabling Nginx default site (port 80/443 = Apache)..."
rm -f /etc/nginx/sites-enabled/default
rm -f /etc/nginx/conf.d/default.conf
# Remove any server{} block listening on 80 from main config
sed -i '/^[[:space:]]*server {/,/^[[:space:]]*}/{ /listen.*80/d; }' /etc/nginx/nginx.conf 2>/dev/null || true

# ---- Phase 3: Create directories ----
echo "[3/8] Creating directories..."
mkdir -p /usr/share/microweber/virtualmin-plugin
mkdir -p /usr/share/microweber/latest
mkdir -p /etc/nginx/ssl/microweber-virtualmin-plugin

# ---- Phase 4: SSL certificate ----
echo "[4/8] Generating SSL certificate..."
openssl req -x509 -nodes -days 3650 \
    -newkey rsa:2048 \
    -keyout /etc/nginx/ssl/microweber-virtualmin-plugin/server.key \
    -out /etc/nginx/ssl/microweber-virtualmin-plugin/server.crt \
    -subj "/C=US/ST=State/L=City/O=Microweber/CN=$(hostname -f)" 2>/dev/null

# ---- Phase 5: Nginx config ----
echo "[5/8] Configuring Nginx..."
# (write the nginx config from Phase 2 above)
# (enable the site)
nginx -t && systemctl reload nginx

# ---- Phase 6: PHP-FPM pool ----
echo "[6/9] Configuring PHP-FPM..."
# (write the FPM pool config from Phase 3 above)
systemctl restart php8.3-fpm

# ---- Phase 7: Supervisor ----
echo "[7/9] Configuring Supervisor..."
# (write the supervisor config from Phase 5 above)
supervisorctl reread
supervisorctl update

# ---- Phase 8: Database Setup ----
echo "[8/9] Creating Dedicated MySQL Database..."
MW_DB_PASS=$(openssl rand -base64 24)
mysql -e "CREATE DATABASE IF NOT EXISTS microweber_manager;"
mysql -e "CREATE USER IF NOT EXISTS 'microweber_plugin'@'127.0.0.1' IDENTIFIED BY '$MW_DB_PASS';"
mysql -e "GRANT ALL PRIVILEGES ON microweber_manager.* TO 'microweber_plugin'@'127.0.0.1';"
mysql -e "FLUSH PRIVILEGES;"

# ---- Phase 9: Deploy Laravel ----
echo "[9/9] Deploying Laravel dashboard..."
cd /usr/share/microweber/virtualmin-plugin
# git clone or copy files here
composer install --no-dev --optimize-autoloader --no-interaction
npm install && npm run build
cp .env.example .env
sed -i "s/DB_PASSWORD=.*/DB_PASSWORD=$MW_DB_PASS/" .env
php artisan key:generate
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Start supervisor processes
supervisorctl start microweber:*

# Open firewall
ufw allow 8443/tcp 2>/dev/null || firewall-cmd --permanent --add-port=8443/tcp 2>/dev/null
ufw reload 2>/dev/null || firewall-cmd --reload 2>/dev/null

echo ""
echo "=== Installation Complete ==="
echo "Dashboard: https://$(hostname -I | awk '{print $1}'):8443"
echo "Run 'php artisan make:filament-user' to create admin account"
```

---

## Troubleshooting

### Nginx won't start

```bash
sudo nginx -t                    # Check config syntax
sudo journalctl -u nginx -n 50  # View logs
sudo ss -tlnp | grep 8443       # Check if port is in use
```

### PHP-FPM socket not found

```bash
ls -la /run/php/microweber-fpm.sock        # Check socket exists
sudo systemctl status php8.3-fpm           # Check FPM status
sudo journalctl -u php8.3-fpm -n 50       # View FPM logs
```

### Supervisor processes not starting

```bash
sudo supervisorctl status microweber:*     # Check status
sudo supervisorctl tail mw-queue-worker_00 # View stdout
sudo supervisorctl tail -f mw-queue-worker_00 stderr  # View stderr
cat /usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log
```

### Permission issues

```bash
# Dashboard storage must be writable
sudo chmod -R 775 /usr/share/microweber/virtualmin-plugin/storage
sudo chmod -R 775 /usr/share/microweber/virtualmin-plugin/bootstrap/cache
```

### Virtualmin CLI not found

```bash
which virtualmin                  # Should return /usr/sbin/virtualmin
virtualmin list-domains --name-only   # Test it works
```
