Totara Mail log plugin by Catalyst IT
===

The default email patch targets Totara 20.2 cores with the TL-47193 mailer refactor
(`core\mail\outgoing_mail` and the `revert_TL_47193_until_t21` fallback). It logs
success/failure for both mailers and queues before either implementation starts.
Older Totara 20/T17 cores using only `get_mailer()` need
`patches/moodlelib-legacy.patch` instead. Match the implementation, not just the
Totara major version. Do not apply both email patches.

This plugin requires changes to core code. For the newer core, run these from
the Totara `server` directory. Dry-run first;
stop on any failure rather than forcing hunks. The existing Ansible task uses
`patches/moodlelib.patch`, so deploy this updated plugin before retrying it.

```sh
patch --batch --forward --fuzz=0 --dry-run lib/moodlelib.php < local/maillog/patches/moodlelib.patch
patch --batch --forward --fuzz=0 --no-backup-if-mismatch --reject-file=- lib/moodlelib.php < local/maillog/patches/moodlelib.patch
patch --batch --forward --fuzz=0 --dry-run totara/reportbuilder/tests/column_test.php < local/maillog/patches/column_test.patch
patch --batch --forward --fuzz=0 --no-backup-if-mismatch --reject-file=- totara/reportbuilder/tests/column_test.php < local/maillog/patches/column_test.patch
mv local/maillog/reportbuilder/embedded/rb_local_maillog_mailqueue_embedded.php totara/reportbuilder/embedded/rb_local_maillog_mailqueue_embedded.php
```

For development, apply the patch to a disposable core copy, lint that copy with
PHP 8.3, then run the standalone regression check. It extracts the real patched
`email_to_user()` and uses mailer/logging stubs; it does not bootstrap Totara,
write to its database, or send mail.

```sh
/usr/local/bin/php -d mail.add_x_header=0 local/maillog/tests/check_moodlelib_patch.php /tmp/maillog-check/moodlelib.php
```

That example runs inside the local Docker container from `/var/www/html/server`,
using a patched disposable copy at `/tmp/maillog-check/moodlelib.php`.

The check covers both mailers, success, failure, queue interception, approved
queue sends, deleted/invalid recipients and hook cancellation. An already-patched
older core must have its old patch reversed before switching core implementations;
review that separately rather than stacking incompatible patches.
