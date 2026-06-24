# FOSSBilling Virtualmin Server Manager

A fully working [Virtualmin](https://www.virtualmin.com/) server manager integration for [FOSSBilling](https://fossbilling.org/), allowing you to automatically provision, suspend, unsuspend, and delete hosting accounts in Virtualmin when orders are placed and managed through FOSSBilling.

---

## Features

| Operation | Status |
|---|---|
| Test server connection | ✅ |
| Create hosting account | ✅ |
| Cancel / delete account | ✅ |
| Change account password | ✅ |
| Change hosting package | ✅ |
| Change primary domain | ✅ |

---

## Requirements

- **FOSSBilling** 0.6.0 or later
- **PHP** 8.1 or later with the `curl` extension enabled
- **Virtualmin** GPL or Pro (tested on Virtualmin 7.x and 8.x)
- Webmin/Virtualmin running on port `10000` (default)
- A dedicated Webmin user for API access (see [Configuration](#configuration))

---

## Installation

1. Download `Virtualmin.php` from this repository
2. Copy it to your FOSSBilling installation:

```
src/library/Server/Manager/Virtualmin.php
```

3. That's it — FOSSBilling will automatically detect the new server manager.

---

## Configuration

### Step 1 — Create a dedicated Webmin user for API access

Using your main root account with 2FA enabled will cause authentication failures since 2FA cannot be passed via the API. Create a dedicated user instead:

1. In Virtualmin go to **Webmin → Webmin Users → Create a new privileged user**
2. Set a username (e.g. `fossbilling`) and a strong password
3. **Do not enable Two-Factor Authentication** on this user
4. Under **Available Webmin modules**, grant access to **Virtualmin Virtual Servers**
5. Save the user

> ⚠️ **Password note:** Avoid passwords containing `!`, `%`, `?` or other shell special characters if you plan to test via curl. The PHP integration handles all characters correctly via base64 encoding.

---

### Step 2 — Add the Virtualmin server in FOSSBilling

1. Go to **System → Hosting Plans and Servers → Servers → Add Server**
2. Fill in the details:

| Field | Value |
|---|---|
| Name | Any label (e.g. `My Virtualmin Server`) |
| Hostname | Your Virtualmin server hostname or IP |
| Username | The dedicated Webmin user (e.g. `fossbilling`) |
| Password | The Webmin user's password |
| Port | `10000` |
| Secure | ✅ Enable (recommended) |
| Manager | Select **Virtualmin** from the dropdown |

3. Click **Test connection** — you should see a success message
4. Save the server

---

### Step 3 — Create a Hosting Plan

1. Go to **System → Hosting Plans and Servers → Hosting Plans → Add Plan**
2. Set the **Name** to exactly match your Virtualmin plan name (case-sensitive)

> The plan name in FOSSBilling **must exactly match** the plan name in Virtualmin (found under **Virtualmin → Account Plans**). This is how FOSSBilling tells Virtualmin which plan to assign when creating an account.

---

### Step 4 — Link your Product to the server

1. Go to **Products → Products & Services → Edit your hosting product**
2. Make sure **Type** is set to **Hosting**
3. Go to the **Configuration** tab
4. Set **Server** to your Virtualmin server
5. Set **Hosting Plan** to the plan you created in Step 3
6. Save

---

## How It Works

When a client's order is activated in FOSSBilling, the server manager calls Virtualmin's [HTTP Remote API](https://www.virtualmin.com/docs/development/remote-api/) (`/virtual-server/remote.cgi`) to create the virtual server using the plan features defined in Virtualmin.

Account creation uses a **fire-and-forget** approach via cURL to avoid web server gateway timeouts (LiteSpeed, Nginx, Apache). FOSSBilling marks the order as active immediately while Virtualmin finishes provisioning the account in the background — typically within 30–90 seconds.

All other operations (suspend, unsuspend, delete, password change, etc.) use synchronous calls since they complete quickly.

---

## Webmin IP Access Control

If Webmin has IP access restrictions enabled, make sure your **FOSSBilling server's IP** is in the allowed list:

**Webmin → Webmin Configuration → IP Access Control**

To find your FOSSBilling server's outbound IP:
```bash
curl ifconfig.me
```

---

## Known Issues

### `order/suspend` returns "Unknown API call" in FOSSBilling 0.7.2
This is a bug in FOSSBilling 0.7.2 itself — the suspend button in some views calls a non-existent route. As a workaround, open the full order detail page and use the suspend action from there, or call the API directly:
```
/api/admin/servicehosting/suspend?id=ORDER_ID
```

### Account shows "failed setup" but was created in Virtualmin
This happens when the web server (especially LiteSpeed) kills the PHP request before Virtualmin finishes. This integration handles it with a fire-and-forget approach — if you still see "failed setup", the account was likely created successfully in Virtualmin. Check Virtualmin's domain list to confirm.

---

## Virtualmin API Reference

This integration uses the following Virtualmin remote API commands:

| Command | Used for |
|---|---|
| `list-domains` | Test connection, synchronize account |
| `create-domain` | Create hosting account |
| `disable-domain` | Suspend account |
| `enable-domain` | Unsuspend account |
| `delete-domain` | Cancel account |
| `modify-domain` | Change password, package, IP |
| `rename-domain` | Change primary domain |
| `create-login-link` | Admin one-click login (falls back to panel URL) |

Full API documentation: https://www.virtualmin.com/docs/development/remote-api/

---

## Contributing

Contributions are welcome! If you find a bug or want to add support for additional Virtualmin features:

1. Fork this repository
2. Create a feature branch (`git checkout -b fix/my-fix`)
3. Commit your changes
4. Open a Pull Request

Please test against a live Virtualmin server before submitting.

---

## License

Licensed under the [Apache License 2.0](https://www.apache.org/licenses/LICENSE-2.0), the same license as FOSSBilling.

---

## Credits

Developed and maintained by the community. Originally built to fill the gap left when FOSSBilling removed its non-functional Virtualmin integration from core.
