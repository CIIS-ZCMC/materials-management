# Real reference data: setup and import guide

Run every command in PowerShell, opened in the project's root folder.

## Before leaving the other computer
Git does **not** carry the real data or the database. Take `mms-R1-data-PRIVATE.zip` (or the folder `storage\app\private\import`) with you, for example on a USB drive.

## 1. Get the latest code
```powershell
git checkout dev
git pull origin dev
composer install
npm install
```

## 2. Put the CSV files in place
Change the path if the zip is not in Downloads.
```powershell
Expand-Archive "$HOME\Downloads\mms-R1-data-PRIVATE.zip" -DestinationPath . -Force
Get-ChildItem storage\app\private\import
```
You should see `categories.csv`, `units.csv` and `unit-aliases.csv`.

## 3. Point to the real database
In `.env`, set `DB_DATABASE=mms_real` (keep the old name in mind for the demo data). Then:
```powershell
php artisan config:clear
php artisan config:show database.connections.mysql.database
```
It must show `mms_real`. MySQL must be running in XAMPP.

## 4. Create the tables, roles and logins
```powershell
php artisan migrate
php artisan db:seed --class=RolePermissionSeeder
php artisan db:seed --class=DummyUserSeeder
```
Answer **yes** if asked to create the database. Never add `--seed` and never run `db:seed` without `--class`: both add demo data.

To start over instead, use `php artisan migrate:fresh` in place of `migrate`. It **erases every table** in the database shown in step 3.

## 5. Dry run, back up, import
```powershell
php artisan mms:import-reference --dry-run

New-Item -ItemType Directory -Force storage\app\private\backups | Out-Null
$dump = (Get-Command mysqldump -ErrorAction SilentlyContinue).Source
if (-not $dump) { $dump = Read-Host "Full path to mysqldump.exe, no quotes (XAMPP: mysql\bin)" }
& $dump -u root --result-file="storage\app\private\backups\mms_real-before-import.sql" mms_real

```type C:\xampp\mysql\bin\mysqldump.exe on the last line

php artisan mms:import-reference
```
Expected on a new database: **33 categories** and **80 units** added, `I.m` and `L.M.` skipped. Running it again adds nothing.

## 6. Check in the browser
```powershell
composer dev
```
Open http://127.0.0.1:8000, log in as `DUMMY-0002` (password `password`), then open Catalog. Items stay empty until R.2.

Set the IAR counters on the IAR numbers screen (Admin, `DUMMY-0001`) before recording a delivery.

## Tests
```powershell
php artisan test --filter=ReferenceImportTest
```

## Parts
| Part | What | State |
|---|---|---|
| R.1 | Categories and units | Done: 6 tests passed, checked in the browser |
| R.2 | Items | Next |
| R.3 | Suppliers | Not built |
| R.4 | Searchable supplier box on the PO form | Not built |
| R.5 | Inspector list: table, screen, import | Not built |
| R.6 | Inspector dropdown on Record and Edit Delivery | Not built |

**Open question before R.2:** merge `I.m` into `L.M.`?

Each new part will bring its own files and may add steps here.

## Never commit
CSV files, backups and `.env`. Check `git status` before every commit.
