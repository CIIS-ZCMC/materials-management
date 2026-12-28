# Real reference data: setup and import guide

Run every command in PowerShell, opened in the project's root folder. Start MySQL in XAMPP first.

| Situation | Follow |
|---|---|
| Finished working on a PC | A |
| Every time you sit down at another PC | B |
| A PC that does not have the real data yet (first time only) | B, then C |
| Sending the project to a new chat | D |

## A. Before leaving a PC
```powershell
git status
git add -A
git status
git commit -m "Describe what changed"
git push origin dev
```
Read the second `git status` before committing. CSV files, backups, `.env` and zip files must not be listed.

Git does **not** carry `.env`, the CSV files or the database. Anything you type into the app (POs, deliveries, DVs) stays on that PC.

## B. Every time, on the PC you are moving to
```powershell
git checkout dev
git pull origin dev
composer install
npm install
php artisan config:clear
php artisan route:clear
php artisan config:show database.connections.mysql.database
```
The last line shows which database you are on: `mms_real` (real data) or your demo database. Check it, then:
```powershell
php artisan migrate
php artisan db:seed --class=RolePermissionSeeder
composer dev
```
Open http://127.0.0.1:8000. No new import is needed on a PC that already has the data.

## C. First time on a PC: load the real data
Do this after B. You can stop `composer dev` with Ctrl+C first.

### C1. Put the CSV files in place
You only need **`mms-R5-data-PRIVATE.zip`**. It holds all the files; the R1, R2, R2b, R2c and R3 zips are earlier stages. Carry it on a USB drive, never through Git. Change the path if the zip is not in Downloads.
```powershell
Expand-Archive "$HOME\Downloads\mms-R5-data-PRIVATE.zip" -DestinationPath . -Force
Get-ChildItem storage\app\private\import
```
You should see `categories.csv`, `units.csv`, `unit-aliases.csv`, `items.csv`, `item-choices.csv`, `suppliers.csv`, `supplier-choices.csv` and `inspectors.csv`.

If you have corrected rows in `items.csv` on a PC, carry that newer folder (`storage\app\private\import`) instead. The zip would overwrite your corrections.

### C2. Point to the real database
In `.env`, set `DB_DATABASE=mms_real` (keep the old name in mind for the demo data). Then:
```powershell
php artisan config:clear
php artisan config:show database.connections.mysql.database
```
It must show `mms_real`.

### C3. Create the tables, roles and logins
```powershell
php artisan migrate
php artisan db:seed --class=RolePermissionSeeder
php artisan db:seed --class=DummyUserSeeder
```
Answer **yes** if asked to create the database. Never add `--seed` and never run `db:seed` without `--class`: both add demo data.

To start over instead, use `php artisan migrate:fresh` in place of `migrate`. It **erases every table** in the database shown in C2.

### C4. Dry run, back up, import
```powershell
php artisan mms:import-reference --dry-run

New-Item -ItemType Directory -Force storage\app\private\backups | Out-Null
$dump = (Get-Command mysqldump -ErrorAction SilentlyContinue).Source
if (-not $dump) { $dump = Read-Host "Full path to mysqldump.exe, no quotes (XAMPP: mysql\bin)" }
& $dump -u root --result-file="storage\app\private\backups\mms_real-before-import.sql" mms_real

php artisan mms:import-reference
```
Expected on a new database: **33 categories**, **81 units**, **10,371 items**, **544 suppliers** and **86 inspectors** added. Skipped: 48 item rows and 5 supplier rows, each with its reason and its row in the workbook. The import may take a minute. Running it again adds nothing.

To bring in a skipped item, correct its row in `items.csv` (save as **CSV UTF-8**) and run the import again.

### C5. Check in the browser
```powershell
composer dev
```
Open http://127.0.0.1:8000, log in as `DUMMY-0002` (password `password`), then open Catalog. Items should be listed there.

Set the IAR counters on the IAR numbers screen (Admin, `DUMMY-0001`) before recording a delivery.

## D. Zip the project for a new chat
Commit first (A), then:
```powershell
git archive -o "$HOME\Downloads\mms-project.zip" HEAD
```
The zip holds only committed files, so uncommitted changes are left out. Ignored files such as `.env` and the CSV files are not in it. Running it again replaces the old zip.

## Tests
```powershell
php artisan test --filter=ReferenceImportTest
```

## Parts
| Part | What | State |
|---|---|---|
| R.1 | Categories and units | Done: 6 tests passed, checked in the browser |
| R.2 | Items | Done: 8 tests passed, checked in the browser |
| R.3 | Suppliers | Done: 10 tests passed, checked in the browser |
| R.4 | Searchable supplier box on the PO form | Done |
| R.5 | Inspector list: table, screen, import | Done |
| R.6 | Inspector dropdown on Record and Edit Delivery | Done: tests and browser check passed |

`I.m` in the old unit list counts as `L.M.` (linear meter).

## Never commit
CSV files, backups and `.env`. Check `git status` before every commit.
