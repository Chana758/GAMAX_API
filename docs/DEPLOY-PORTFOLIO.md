# Free portfolio demo: Neon + Render + Vercel

A demo for showing the project, at $0. Nothing has to be kept running: the API sleeps when nobody
uses it and wakes up by itself (about a minute) when somebody opens the site. For a real shop use
the VPS setup in [DEPLOY.md](DEPLOY.md): the demo has no queue worker, no scheduler, no emails and
no KHQR.

Merge the branch into `main` first in both repositories.

## 1. Database: Neon
1. Create a project on neon.com (region: Singapore, close to the Render region).
2. Copy the connection string **without** "Connection pooling". It starts with `postgresql://`
   and contains `sslmode=require`.

## 2. Website: Vercel
1. Add New > Project > import `EC-GAMAX-Front` (Vite is recognised by itself).
2. Environment variables:
   - `VITE_API_BASE_URL` = `https://gammax-api.onrender.com/api/v1` (corrected in step 4 if Render gives another name)
   - `VITE_DEMO` = `true`
3. Deploy and copy the address, for example `https://gammax.vercel.app`.

## 3. API: Render
1. New > Blueprint > choose `GAMAX_API` (it reads `render.yaml`).
2. Fill in:
   - `DB_URL`: the Neon connection string
   - `FRONTEND_URL`: the Vercel address, no `/` at the end
   - `ADMIN_PASSWORD`: a strong password only you know (login: `admin@gammax.demo`)
3. The first start creates the tables and the demo data. Then `https://<your-api>.onrender.com/up` answers.

## 4. Connect
If the Render address is not `gammax-api.onrender.com`, correct `VITE_API_BASE_URL` in Vercel and
**redeploy** (Vite reads the variables only while building).

## Logins to share

| Who | Email | Password |
|---|---|---|
| Staff (admin panel) | `staff@gammax.demo` | `Demo12345` |
| Customer | `customer@gammax.demo` | `Demo12345` |

Keep the admin login private. The shared accounts can't change their profile or password.

## Never put on the demo
`BAKONG_TOKEN` (visitors could send real money), the Gmail password, or the Telegram bot token.

## Start the demo data again
In Neon's SQL editor run `DROP SCHEMA public CASCADE; CREATE SCHEMA public;` on the **demo** database
(it deletes everything in it), then in Render: Manual Deploy > Restart service.
Photos uploaded in the admin disappear when the free server sleeps.
