# 09 — Deployment Guide

> **Purpose**: Step-by-step instructions for installing both the Virtualmin Perl plugin and the Laravel dashboard on a Virtualmin server.

---

## Prerequisites

### Server Requirements

| Requirement | Minimum | Recommended |
|-------------|---------|-------------|
| **OS** | Ubuntu 22.04 / AlmaLinux 9 | Ubuntu 24.04 LTS |
| **RAM** | 2 GB | 4 GB+ |
| **Disk** | 20 GB | 50 GB+ |
| **Virtualmin** | 7.x | Latest GPL or Pro |
| **PHP** | 8.2 | 8.3 |
| **Composer** | 2.x | Latest |
| **Node.js** | 18.x | 20.x LTS |
| **MySQL/MariaDB** | 8.0 / 10.6 | Latest |

### Virtualmin Must Be Installed First

```bash
# Download and run the Virtualmin installer
wget https://software.virtualmin.com/gpl/scripts/virtualmin-install.sh
chmod +x virtualmin-install.sh
sudo ./virtualmin-install.sh
```

After installation, access Virtualmin at `https://your-server:10000`.

---

## Phase 1: Install the Virtualmin Plugin

### Step 1.1: Determine Webmin Root

```bash
# RHEL/CentOS/AlmaLinux/Rocky:
WEBMIN_ROOT="/usr/libexec/webmin"

# Debian/Ubuntu:
WEBMIN_ROOT="/usr/share/webmin"

# Verify:
ls $WEBMIN_ROOT/virtual-server/  # Should exist
```

### Step 1.2: Create Plugin Directory

```bash
sudo mkdir -p $WEBMIN_ROOT/virtualmin-microweber
sudo mkdir -p $WEBMIN_ROOT/virtualmin-microweber/scripts
sudo mkdir -p $WEBMIN_ROOT/virtualmin-microweber/help
sudo mkdir -p $WEBMIN_ROOT/virtualmin-microweber/lang
sudo mkdir -p $WEBMIN_ROOT/virtualmin-microweber/images
```

### Step 1.3: Copy Plugin Files

```bash
# From the project repository:
cd /path/to/virtualmin-plugin/plugin

sudo cp module.info                          $WEBMIN_ROOT/virtualmin-microweber/
sudo cp virtual_feature.pl                   $WEBMIN_ROOT/virtualmin-microweber/
sudo cp virtualmin-microweber-lib.pl         $WEBMIN_ROOT/virtualmin-microweber/
sudo cp index.cgi                            $WEBMIN_ROOT/virtualmin-microweber/
sudo cp config                               $WEBMIN_ROOT/virtualmin-microweber/
sudo cp config.info                          $WEBMIN_ROOT/virtualmin-microweber/
sudo cp scripts/install-microweber.sh        $WEBMIN_ROOT/virtualmin-microweber/scripts/
sudo cp scripts/uninstall-microweber.sh      $WEBMIN_ROOT/virtualmin-microweber/scripts/
sudo cp lang/en                              $WEBMIN_ROOT/virtualmin-microweber/lang/
sudo cp help/intro.html                      $WEBMIN_ROOT/virtualmin-microweber/help/
```

### Step 1.4: Set Permissions

```bash
sudo chmod 755 $WEBMIN_ROOT/virtualmin-microweber/*.cgi
sudo chmod 755 $WEBMIN_ROOT/virtualmin-microweber/scripts/*.sh
sudo chmod 644 $WEBMIN_ROOT/virtualmin-microweber/*.pl
sudo chmod 644 $WEBMIN_ROOT/virtualmin-microweber/module.info
sudo chmod 644 $WEBMIN_ROOT/virtualmin-microweber/config
sudo chmod 644 $WEBMIN_ROOT/virtualmin-microweber/config.info
```

### Step 1.5: Register with Webmin

```bash
# Option A: Restart Webmin (picks up new modules automatically)
sudo systemctl restart webmin

# Option B: Install via Webmin UI
# Go to: Webmin → Webmin Configuration → Webmin Modules
# Upload the .wbm.gz package
```

### Step 1.6: Enable the Feature in Virtualmin

1. Log in to Virtualmin at `https://your-server:10000`
2. Navigate to **System Settings → Features and Plugins**
3. Find **"Microweber CMS Manager"** in the list
4. Check the checkbox → Click **Save**
5. The feature is now available when creating/editing Virtual Servers

### Step 1.7: Configure Plugin Settings

1. Go to **Webmin → Servers → Microweber CMS Manager** (or access via `$WEBMIN_ROOT/virtualmin-microweber/`)
2. Click **Module Config**
3. Set:
   - **Laravel Dashboard URL**: `https://control.yourdomain.com` (or `https://localhost:8443`)
   - **Shared Microweber Path**: `/usr/share/microweber/latest`
   - **Default Installation Type**: `symlink`
   - **Default Database Driver**: `sqlite`

---

## Phase 2: Install the Laravel Dashboard

### Step 2.1: Create a Virtual Server for the Dashboard

```bash
# Via CLI:
sudo virtualmin create-domain \
    --domain control.yourdomain.com \
    --pass "$(openssl rand -base64 24)" \
    --plan "Default Plan" \
    --features-from-plan

# OR via Virtualmin UI:
# Virtualmin → Create Virtual Server
# Domain: control.yourdomain.com
# PHP version: 8.3
# Enable: Web, SSL, MySQL
```

### Step 2.2: Install Laravel Application

```bash
# Switch to the domain user
sudo su - control  # or whatever the domain user is

# Navigate to home
cd ~/

# Clone the repository
git clone https://github.com/your-org/virtualmin-microweber-dashboard.git

# Set up Laravel in public_html
cd public_html

# Remove default files
rm -rf *

# Install from the cloned repo
cp -r ~/virtualmin-microweber-dashboard/* .
cp ~/virtualmin-microweber-dashboard/.* . 2>/dev/null || true

# Install PHP dependencies
composer install --no-dev --optimize-autoloader

# Install Node dependencies & build assets
npm install
npm run build

# Configure environment
cp .env.example .env
php artisan key:generate
```

### Step 2.3: Configure Environment

Edit `.env`:

```env
APP_NAME="Microweber Manager"
APP_ENV=production
APP_KEY=  # Generated above
APP_DEBUG=false
APP_URL=https://control.yourdomain.com

# Database (using the domain's MySQL database)
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=control_dashboard
DB_USERNAME=control
DB_PASSWORD=your_mysql_password

# Virtualmin API
VIRTUALMIN_HOST=https://localhost:10000
VIRTUALMIN_USER=root
VIRTUALMIN_PASS=your_root_password
VIRTUALMIN_VERIFY_SSL=false
VIRTUALMIN_DASHBOARD_URL=https://control.yourdomain.com

# Webhook Security
VIRTUALMIN_WEBHOOK_KEY=generate_a_random_key_here

# Microweber Shared Paths
MW_SHARED_APP=/usr/share/microweber/latest
MW_SHARED_MODULES=/usr/share/microweber/latest/Modules
MW_SHARED_TEMPLATES=/usr/share/microweber/latest/Templates
```

### Step 2.4: Configure Apache Document Root

Virtualmin sets the document root to `/home/control/public_html`. Laravel needs it to point to the `public/` subdirectory:

```bash
# Option A: Symlink (simplest)
cd /home/control
mv public_html public_html_laravel
ln -s public_html_laravel/public public_html

# Option B: Modify Apache config via Virtualmin
# Virtualmin → Edit Virtual Server → Website Options
# Document Root: /home/control/public_html/public
```

### Step 2.5: Run Migrations

```bash
php artisan migrate --force
```

### Step 2.6: Create Admin User

```bash
# If using Filament:
php artisan make:filament-user

# Enter admin details when prompted
```

### Step 2.7: Set File Permissions

```bash
# As root:
sudo chown -R control:control /home/control/public_html
sudo chmod -R 755 /home/control/public_html
sudo chmod -R 775 /home/control/public_html/storage
sudo chmod -R 775 /home/control/public_html/bootstrap/cache
```

### Step 2.8: Configure SSL Certificate

```bash
# Request Let's Encrypt certificate via Virtualmin
sudo virtualmin generate-letsencrypt-cert --domain control.yourdomain.com --renew 2
```

---

## Phase 3: Download Microweber Shared Files

### Step 3.1: Create Shared Directory

```bash
sudo mkdir -p /usr/share/microweber
sudo chown root:root /usr/share/microweber
```

### Step 3.2: Download via Laravel Dashboard

1. Log in to `https://control.yourdomain.com/admin`
2. Navigate to **Microweber Management → Version**
3. Click **"Check for Updates"** / **"Download"**
4. Wait for the download job to complete

OR via CLI:

```bash
cd /home/control/public_html
sudo -u control php artisan microweber:download
```

### Step 3.3: Verify Installation

```bash
ls -la /usr/share/microweber/latest/
# Should contain artisan, composer.json, config/, public/, src/, vendor/
```

---

## Phase 4: Configure Queue Worker (Required for Background Jobs)

### Step 4.1: Set Up Supervisor

```bash
sudo apt install supervisor  # Debian/Ubuntu
# or
sudo dnf install supervisor  # RHEL/AlmaLinux

sudo systemctl enable supervisor
sudo systemctl start supervisor
```

### Step 4.2: Create Worker Config

```ini
# /etc/supervisor/conf.d/microweber-dashboard.conf

[program:microweber-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /home/control/public_html/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=control
numprocs=2
redirect_stderr=true
stdout_logfile=/home/control/public_html/storage/logs/worker.log
stopwaitsecs=3600
```

### Step 4.3: Start Worker

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start microweber-worker:*
```

---

## Phase 5: Configure Scheduler (Required for Periodic Tasks)

### Step 5.1: Add Cron Entry

```bash
# As root or the domain user:
echo "* * * * * cd /home/control/public_html && php artisan schedule:run >> /dev/null 2>&1" | sudo crontab -u control -
```

### Step 5.2: Verify Scheduler

```bash
sudo -u control php /home/control/public_html/artisan schedule:list
```

---

## Phase 6: Test the Complete Flow

### Test 1: Create a Domain with Microweber

```bash
# Via CLI:
sudo virtualmin create-domain \
    --domain test.yourdomain.com \
    --pass "testpass123" \
    --plan "Microweber Plan" \
    --features-from-plan
```

Expected result:
- Domain created with Linux user, Apache config, DNS
- Microweber installed in `/home/test/microweber/`
- `public_html` symlinked to `microweber/public`
- Webhook sent to Laravel dashboard
- `MicroweberInstallation` record created in dashboard DB
- Site accessible at `https://test.yourdomain.com`

### Test 2: Verify Dashboard

1. Go to `https://control.yourdomain.com/admin`
2. Navigate to **Microweber Management → Installations**
3. Verify `test.yourdomain.com` appears in the list
4. Click **"Open Microweber Admin"** → should open `https://test.yourdomain.com/admin`

### Test 3: Delete Domain

```bash
sudo virtualmin delete-domain --domain test.yourdomain.com
```

Expected result:
- Domain and all files removed by Virtualmin
- Plugin `feature_delete()` runs cleanup
- Webhook notifies Laravel dashboard
- `MicroweberInstallation` record removed

---

## Quick Reference: File Locations

| Component | Path |
|-----------|------|
| **Virtualmin Plugin** | `/usr/libexec/webmin/virtualmin-microweber/` or `/usr/share/webmin/virtualmin-microweber/` |
| **Laravel Dashboard** | `/home/control/public_html/` |
| **Shared Microweber** | `/usr/share/microweber/latest/` |
| **MW Installations** | `/home/{domain_user}/microweber/` |
| **Queue Worker Logs** | `/home/control/public_html/storage/logs/worker.log` |
| **Laravel Logs** | `/home/control/public_html/storage/logs/laravel.log` |
| **Webmin Logs** | `/var/webmin/miniserv.log` |
| **Plugin Config** | `/etc/webmin/virtualmin-microweber/config` |

---

## Troubleshooting

### Plugin Not Showing in Features List

```bash
# Check module is registered
ls /usr/libexec/webmin/virtualmin-microweber/module.info

# Restart Webmin
sudo systemctl restart webmin

# Check Webmin error log
tail -f /var/webmin/miniserv.error
```

### Webhook Not Received

```bash
# Check Laravel logs
tail -f /home/control/public_html/storage/logs/laravel.log

# Test webhook manually
curl -X POST https://control.yourdomain.com/api/virtualmin/webhook \
    -d "event=installed&domain=test.com&user=test&home=/home/test" \
    -H "X-Webhook-Key: your_webhook_key"
```

### Microweber Not Installing

```bash
# Check shared files exist
ls /usr/share/microweber/latest/artisan

# Run install script manually
sudo -u domain_user /usr/libexec/webmin/virtualmin-microweber/scripts/install-microweber.sh \
    /home/domain_user/microweber \
    /usr/share/microweber/latest \
    /home/domain_user/public_html \
    domain_user \
    domain_user \
    php8.3 \
    example.com

# Check permissions
ls -la /home/domain_user/
ls -la /home/domain_user/microweber/
ls -la /home/domain_user/public_html
```

### Permission Issues

```bash
# Fix ownership
sudo chown -R domain_user:domain_user /home/domain_user/microweber
sudo chmod -R 755 /home/domain_user/microweber
sudo chmod -R 775 /home/domain_user/microweber/storage
sudo chmod -R 775 /home/domain_user/microweber/userfiles
```
