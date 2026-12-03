# Sharing the App on Local Network (LAN / Wi-Fi)

This guide explains how to run the system so your office mates on the same Wi-Fi or LAN can access it through your laptop's IPv4 address.

**Your laptop's IPv4 (current):** `10.10.177.234`
*(Your IP is different on every network (office, home) and can change when your DHCP lease renews. Check it with `ipconfig`, then update `APP_URL` in `.env` and the URLs below. `vite.config.ts` and `bootstrap/app.php` pick the IP up automatically, so they never need editing.)*

---

## Contents

1. [Which method should I use?](#1-which-method-should-i-use)
2. [One-time setup](#2-one-time-setup)
3. [Method A: Working alone (localhost)](#3-method-a-working-alone-localhost)
4. [Method B: Quick Share (recommended for testing)](#4-method-b-quick-share-recommended-for-testing)
5. [Method C: Live Dev Share](#5-method-c-live-dev-share)
6. [Switching networks (office ↔ home)](#6-switching-networks-office--home)
7. [Troubleshooting](#7-troubleshooting)

---

## 1. Which method should I use?

| Situation | Method | Command(s) | Share with mate? |
|---|---|---|---|
| Working by yourself | **A: Localhost** | `composer dev` | No |
| Mate just needs to view/test the app | **B: Quick Share** | `npm run build` + `php artisan serve --host=0.0.0.0 --port=8000` | Yes |
| You're coding while your mate watches | **C: Live Dev Share** | `php artisan serve --host=0.0.0.0 --port=8000` + `npm run dev -- --host` (2 terminals) | Yes |

> ### ⚠️ The `--host` rule
> Both servers must be started with their host flag, or only **your own** browser can reach them:
> - `php artisan serve` alone binds to `127.0.0.1`. Always add `--host=0.0.0.0 --port=8000`.
> - `composer dev` also binds to localhost, so it **only works for you.** While it is running, `http://10.10.177.234:8000` gives `ERR_CONNECTION_REFUSED`, for you and for your mate.
>
> **To share the app, use Method B or C instead of `composer dev`.**

---

## 2. One-time setup

Do these before sharing for the first time. Only 2.1 needs re-checking when your IP changes.

### 2.1 `.env` settings

To prevent the **419 Page Expired** error, make sure `.env` contains:

```env
APP_URL=http://10.10.177.234:8000
SESSION_DOMAIN=null
```

`APP_URL` must match the IP you are currently using. `.env` is not committed to git, so each machine (office laptop, home PC) keeps its own value.

After any change to `.env`, run:

```powershell
php artisan optimize:clear
```

### 2.2 Windows Firewall

Allow inbound traffic so your mate can reach your laptop:

1. Open **Windows Defender Firewall → Advanced Settings → Inbound Rules**.
2. Allow **TCP ports `8000` and `5173`**.
3. Set your network profile to **Private** in Windows Wi-Fi settings.

### 2.3 `bootstrap/app.php` (trusted hosts)

Laravel only answers requests for hosts it trusts. Instead of hardcoding your IP, read it from `APP_URL`:

```php
$middleware->trustHosts(at: array_filter([
    parse_url((string) env('APP_URL'), PHP_URL_HOST),
    'localhost',
    '127.0.0.1',
]));
```

With this in place, changing `APP_URL` in `.env` is all you need. Nothing to edit in the code, so it is safe to push and pull between machines.

### 2.4 `vite.config.ts` (Method C only)

The config detects this computer's LAN IP every time Vite starts, so the same file works at the office and at home:

```ts
import { networkInterfaces } from 'node:os';

const lanIp =
    Object.values(networkInterfaces())
        .flat()
        .find(
            (i) =>
                i && !i.internal && String(i.family).replace('IPv', '') === '4',
        )?.address ?? 'localhost';

// ...
server: {
    host: '0.0.0.0',
    hmr: {
        host: lanIp,
    },
    // ...
}
```

Notes:

- The IP is read **at startup**, so restart `npm run dev -- --host` after switching networks.
- It picks the **first** non-internal IPv4 address. If a VPN, VirtualBox, Docker or WSL adapter is active, it may pick that one instead of your Wi-Fi IP. To check, temporarily add `console.log(lanIp)` under the `lanIp` definition and compare it with `ipconfig`.

---

## 3. Method A: Working alone (localhost)

Use this when you don't need to share your screen.

```powershell
composer dev
```

Open: <http://localhost:8000>

---

## 4. Method B: Quick Share (recommended for testing)

Use this when your mate just needs to look at the app right now and you don't need live code updates.

1. Stop all running terminals (including `composer dev`).
2. Build the frontend:
   ```powershell
   npm run build
   ```
3. Start the server:
   ```powershell
   php artisan serve --host=0.0.0.0 --port=8000
   ```
4. Tell your mate to open: **<http://10.10.177.234:8000>**

> **Note:** Re-run `npm run build` every time you change React code.

---

## 5. Method C: Live Dev Share

Use this when you want to share the app **and** have the React frontend auto-reload as you edit code. This needs **two separate terminals**.

**Terminal 1: Laravel backend**
```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

**Terminal 2: Vite frontend**
```powershell
npm run dev -- --host
```

Your mate opens: **<http://10.10.177.234:8000>**

To confirm the backend is really listening on all interfaces, run this in a third terminal:

```powershell
netstat -ano | findstr :8000
```

You should see `0.0.0.0:8000 ... LISTENING`. If it shows `127.0.0.1:8000`, `php artisan serve` was started without `--host=0.0.0.0`.

---

## 6. Switching networks (office ↔ home)

When you move to a different network:

1. Run `ipconfig` and note the **IPv4 Address** of your Wi-Fi (or Ethernet) adapter.
2. Update `APP_URL` in `.env` to `http://<new-ip>:8000`.
3. Run `php artisan optimize:clear`.
4. Restart both servers (Method B or C). Vite re-detects the IP on startup.
5. Clear cookies for the new address, or use an Incognito window, to avoid a `419`.

`vite.config.ts` and `bootstrap/app.php` need no changes.

---

## 7. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| **`ERR_CONNECTION_REFUSED`** on `10.10.177.234:8000` (even on your own laptop) | Nothing is listening on that address. Usually `php artisan serve` was started without `--host=0.0.0.0`, or `composer dev` is running. | Stop it (Ctrl+C) and run `php artisan serve --host=0.0.0.0 --port=8000`. Verify with `netstat -ano \| findstr :8000`. |
| **"419 Page Expired"** when logging in | Laravel's security token is mismatched from switching between `localhost` and `10.10.177.234`, or `APP_URL` has a stale IP. | Clear browser cookies for `10.10.177.234:8000`, or use an Incognito window. Confirm `APP_URL` matches your current IP and run `php artisan optimize:clear`. |
| **"400 Bad Request"** or invalid host error | The IP in the address bar is not in Laravel's trusted hosts. | Check that `APP_URL` has your current IP and that `bootstrap/app.php` reads it (see [2.3](#23-bootstrapappphp-trusted-hosts)). Run `php artisan optimize:clear`. |
| **Black screen / no CSS** on your mate's browser | Vite isn't running with `--host`, or `lanIp` resolved to the wrong adapter (VPN, VirtualBox, WSL). | Use Method B (`npm run build`), or run `npm run dev -- --host` and check `lanIp` as described in [2.4](#24-viteconfigts-method-c-only). |
| **Mate can't connect at all** | Windows Firewall is blocking the ports. | See [2.2 Windows Firewall](#22-windows-firewall): allow TCP `8000` and `5173`, and set the network to Private. |
| **"Network Error" / timeout** on mate's PC | Client Isolation (common on hospital/office Wi-Fi) blocks laptop-to-laptop traffic. | Ask IT whether the network blocks it. Test by having your mate run `ping 10.10.177.234` in Command Prompt. If it fails, the network is blocking you. |

### Quick checklist when something fails

- [ ] Not using `composer dev` while sharing
- [ ] `php artisan serve` started with `--host=0.0.0.0 --port=8000`, and `npm run dev -- --host` (Method C)
- [ ] `netstat -ano | findstr :8000` shows `0.0.0.0:8000`
- [ ] `APP_URL` in `.env` and the URL you open match your current IPv4 (`ipconfig`)
- [ ] Ran `php artisan optimize:clear` after editing `.env`
- [ ] Restarted Vite after switching networks
- [ ] Firewall allows ports `8000` and `5173`; network profile is Private
- [ ] Mate can `ping 10.10.177.234`