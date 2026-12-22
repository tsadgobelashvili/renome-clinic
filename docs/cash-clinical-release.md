# Cash closing and targeted clinical fixes release

Production has not been accessed. Run these commands only during the approved production release, from the application directory, as its service user. Substitute the verified deployment path and PHP binary where applicable.

1. Obtain a normal production backup using the existing backup procedure. Record the current release for rollback. Fetch and inspect the approved commit, keeping automated closing disabled before changing the running release. Use the normal maintenance/atomic-release procedure so requests cannot execute the new code before both migrations finish. Do not discard server-local changes or use a forced Git update.
2. The following Bash helper persistently sets only the closing switch, follows a shared `.env` symlink, then rebuilds cached configuration. Define it in the production application directory:

```bash
set_cash_auto() {
    case "$1" in true|false) ;; *) return 1 ;; esac
    local env_file
    env_file="$(readlink -f .env)" || return 1
    test -f "$env_file" || return 1
    sed -i '/^[[:space:]]*CASHBOX_AUTOMATIC_CLOSING_ENABLED[[:space:]]*=/d' "$env_file" &&
    printf '\nCASHBOX_AUTOMATIC_CLOSING_ENABLED=%s\n' "$1" >> "$env_file" &&
    php artisan config:cache
}
set_cash_auto false
```

3. Prepare the approved release and dependencies through the existing release process (`composer install --no-dev --prefer-dist --optimize-autoloader`). Apply these additive migrations from that release before exposing its code:

```bash
php artisan migrate --path=database/migrations/2026_12_22_120000_create_cashbox_closing_audits.php --path=database/migrations/2026_12_22_130000_add_english_names_to_employees.php --force
php artisan migrate:status --path=database/migrations/2026_12_22_120000_create_cashbox_closing_audits.php --path=database/migrations/2026_12_22_130000_add_english_names_to_employees.php
php artisan config:cache
php artisan view:cache
```

The first migration adds closing audit evidence; the second adds nullable Employee English-name fields. Already-applied migrations are skipped. Neither migration backfills financial records or employee names. Publish the release, reload PHP through the existing deployment process, and leave maintenance mode only after migration/cache commands succeed.

4. Verify scheduler configuration, using the same service account/PHP as cron:

```bash
date -Is
php -r 'echo (new DateTimeImmutable("now", new DateTimeZone("Asia/Tbilisi")))->format("c"), PHP_EOL;'
crontab -l
php artisan schedule:list
php artisan tinker --execute="dump(config('cashbox.automatic_closing_enabled'));"
```

Expected switch: `false`. `cashbox:close-due` is registered every minute with overlap protection; its due-date logic closes the current day only from 23:59 Asia/Tbilisi and catches up missed eligible dates. Verify one existing cron invocation of `schedule:run` per minute. If absent, add exactly one entry with verified absolute paths:

```cron
* * * * * cd /absolute/path/to/renome-clinic && umask 077 && /absolute/path/to/php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

Do not add a duplicate or remove existing backup/scheduler jobs. Production paths, crontab and clock have not been verified remotely.

5. Before activation, the Owner must manually close outstanding operational dates through December 21, 2026; review discrepancies and missing historical counts; confirm manual carry-forward, Cash Addition allocations and retained-cash availability; and resolve negative/inconsistent balances or legacy carry dependencies. Use the authorized audited correction workflow with reasons and explicit review. Never substitute a calculated amount for a historical physical count. Review eligible missed dates too: activation may close them immediately, in order.
6. Only after that review, define the helper above in the active application directory and activate:

```bash
set_cash_auto true
php artisan tinker --execute="dump(config('cashbox.automatic_closing_enabled'));"
php artisan schedule:list
```

Expected switch: `true`. The next existing cron tick processes due dates, never dates before December 22, 2026. Inspect the closing audit history and sanitized application logs after execution. `cashbox:close-due` and `schedule:run` execute work; neither is a read-only verification command. No separate queue worker is required.

Disable safely at any time, using the same helper:

```bash
set_cash_auto false
php artisan tinker --execute="dump(config('cashbox.automatic_closing_enabled'));"
```

Expected switch: `false`. Keep both migrations, confirmed names, audited corrections and completed closings. Do not roll back populated audit/name tables or automatically undo financial records. Manual closing and authorized corrections remain available. Use the compatible previous release only through the normal rollback process.
