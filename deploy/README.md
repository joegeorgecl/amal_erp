# Putting the software on a server

You need:

- A new VPS with **Ubuntu 24.04**, 2 CPU cores, 4 GB memory and 40 GB disk or more. Nothing else should run on it.
- A domain. All shops use the same address and sign in with their Shop ID. You can use a part of a domain you already have, such as `pos.yourdomain.com`.

Replace `pos.yourdomain.com` below with your own address.

## 1. Point the domain to the server

Where you bought the domain, add one DNS record of type **A**: name `pos`, value the IP address of the server. If you use Cloudflare, choose "DNS only" (grey cloud). Changes can take up to a few hours. If the provider has a firewall, open ports 22, 80 and 443 only.

## 2. Install

Sign in to the server (`ssh root@the-ip-address`), then:

    git clone https://github.com/joegeorgecl/amal_erp.git /var/www/pos-erp
    bash /var/www/pos-erp/deploy/install.sh pos.yourdomain.com

It installs PostgreSQL 17, PHP 8.4, Node and the Caddy web server, makes its own database password and starts everything. If it stops with an error, correct that and run the second command again.

## 3. Create your Super Admin

    cd /var/www/pos-erp/backend
    sudo -u www-data php8.4 artisan platform:create-admin you@example.com "Your name"

It asks for a password. Use a new, long one. Then open `https://pos.yourdomain.com/admin`, add your plans and your first shop. Each shop gets a Shop ID, starting at 1001. Send the owner the link you see: it lets them set a password, and shows the Shop ID and username. After that, shops sign in at `https://pos.yourdomain.com`.

## Later changes

After new code is on GitHub:

    sudo bash /var/www/pos-erp/deploy/update.sh

It makes a backup, gets the new version, updates every shop's database and starts again. The software is paused for a minute or two, so do it when shops are closed.

## Backups

Every night at 02:30 all databases and the settings are saved in `/var/backups/pos-erp`, and kept for 14 days. To make one now: `sudo bash /var/www/pos-erp/deploy/backup.sh`

**These are on the same server. If the server is lost, so are they.** Copy the folder to another place regularly, or turn on the backups of your VPS provider. The folder contains passwords and all shop data, so keep the copies private.

To put one database back (this replaces what is in it now):

    cd /var/www/pos-erp/backend
    sudo -u www-data php8.4 artisan down
    sudo -u postgres pg_restore --clean --if-exists --exit-on-error --single-transaction -d DATABASE < /var/backups/pos-erp/DATE/DATABASE.dump
    sudo -u www-data php8.4 artisan up

If PostgreSQL does not use port 5432 (see `DB_PORT` in `backend/.env`), add `-p PORT`.

## When something is wrong

| | |
|---|---|
| Errors of the software | `/var/www/pos-erp/backend/storage/logs` |
| Web server and certificates | `journalctl -u caddy -n 50` |
| Is everything running? | `systemctl status caddy php8.4-fpm postgresql` |

`backend/.env` on the server holds the passwords. Never copy it to GitHub.
