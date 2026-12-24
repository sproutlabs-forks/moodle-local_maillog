<?php
/** Standalone regression check: run against a patched core copy, without loading Totara or sending mail. */

namespace local_maillog {
    class helper {
        public static array $logs = [];
        public static function log_mail(...$args) {
            self::$logs[] = $args;
        }
    }
}

namespace core\mail {
    readonly class address {
        public function __construct(public string $email, public ?string $name = null) {}
    }
    class outgoing_mail {
        public $sender, $from, $subject, $message_id, $text_body;
        public array $to = [], $reply_to = [];
    }
    class mailer {
        public static int $sends = 0;
        public static bool $fail = false;
        public static function instance() { return new self(); }
        public function send($mail) {
            self::$sends++;
            if (self::$fail) {
                throw new \Exception('Simulated SMTP failure');
            }
        }
    }
}

namespace core\hook {
    class email_to_user_inspect_outgoing_mail {
        public static bool $cancel = false;
        public function __construct(public $mail, public $user) {}
        public function execute() {}
        public function is_cancelled() { return self::$cancel; }
        public function get_cancellation_reasons() { return ['Simulated cancellation']; }
    }
}

namespace core\event {
    class email_failed {
        public static function create($data) { return new self(); }
        public function trigger() {}
    }
}

namespace core_user {
    class email_bounce_counter {
        public function __construct($user) {}
        public function increase_send_count() {}
    }
}

namespace {
    if (PHP_SAPI !== 'cli') { exit; }
    if ($argc !== 2) { die("Usage: php check_moodlelib_patch.php /path/to/patched/moodlelib.php\n"); }
    const DEBUG_DEVELOPER = 1;
    const DEBUG_NORMAL = 2;
    const CLI_SCRIPT = false;
    const LOCAL_MAILLOG_STATUS_QUEUED = 1;

    set_error_handler(function($severity, $message, $file, $line) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    function check($condition, $message) {
        if (!$condition) { throw new \RuntimeException($message); }
    }
    function right_to_left() { return false; }
    function debugging(...$args) {}
    function fullname($user, $override = false) { return 'Test User'; }
    function validate_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
    function email_should_be_diverted($email) { return false; }
    function over_bounce_threshold($user) { return false; }
    function get_config($component, $name) { return $GLOBALS['queue']; }
    function get_string($name) { return $name; }
    function generate_email_messageid() { return '<test@example.test>'; }
    function get_mailer() { return new legacy_mailer(); }

    class core_text {
        public static function entities_to_utf8($text) { return $text; }
    }
    class context_system {
        public static function instance() { return new self(); }
    }
    class theme_settings {
        public function __construct($theme, $tenant) {}
        public function is_tenant_branding_enabled() { return true; }
        public function get_property($group, $name) { return ['value' => '']; }
    }
    class test_renderer {
        public function render_from_template($name, $context) {
            return $context[basename($name) === 'email_subject' ? 'subject' : 'body'];
        }
    }
    class test_page {
        public $theme = null;
        public function get_renderer($name) { return new test_renderer(); }
    }
    #[\AllowDynamicProperties]
    class legacy_mailer {
        public $From, $FromName, $SMTPDebug = false, $MessageID = '', $ErrorInfo = 'Simulated SMTP failure';
        public function addAddress(...$args) {}
        public function addReplyTo(...$args) {}
        public function isHTML($html) {}
        public function send() {
            \core\mail\mailer::$sends++;
            return !\core\mail\mailer::$fail;
        }
    }

    $source = file_get_contents($argv[1]);
    check(preg_match('/function email_to_user\(.*?\n}\n/s', $source, $match) === 1, 'Cannot locate email_to_user');
    eval($match[0]);
    $CFG = (object)['noreplyaddress' => 'sender@example.test', 'wwwroot' => 'https://example.test'];
    $PAGE = new test_page();
    $SITE = (object)['fullname' => 'Test', 'shortname' => 'Test'];
    $DB = null;
    $user = (object)['id' => -1, 'email' => 'recipient@example.test', 'mailformat' => 0];
    $from = (object)['id' => -2, 'email' => 'sender@example.test', 'maildisplay' => 1];
    $cases = 0;
    foreach ([false, true] as $legacy) {
        $CFG->revert_TL_47193_until_t21 = $legacy;
        foreach (['sent', 'failed', 'queued', 'approved', 'deleted', 'invalid'] as $case) {
            $queue = in_array($case, ['queued', 'approved']);
            \core\mail\mailer::$fail = $case === 'failed';
            \core\mail\mailer::$sends = 0;
            \local_maillog\helper::$logs = [];
            $recipient = clone $user;
            $recipient->deleted = $case === 'deleted';
            if ($case === 'invalid') { $recipient->email = 'invalid-address'; }
            $result = email_to_user($recipient, $from, 'Subject', 'Body', '', '', '', true, '', '', 79, [], false, $case === 'approved');
            $logs = \local_maillog\helper::$logs;
            check(count($logs) === 1, "$case: expected exactly one log");
            $success = !in_array($case, ['failed', 'deleted', 'invalid']);
            check($result === $success && $logs[0][0] === $success, "$case: incorrect outcome");
            $sent = in_array($case, ['sent', 'failed', 'approved']);
            check(\core\mail\mailer::$sends === (int)$sent, "$case: incorrect send count");
            if ($sent) { check($logs[0][3] === 'sender@example.test', "$case: incorrect sender"); }
            if ($case === 'queued') { check($logs[0][15] === LOCAL_MAILLOG_STATUS_QUEUED, 'Queue status missing'); }
            if (!$legacy && $case === 'failed') { check($logs[0][1] === 'Simulated SMTP failure', 'SMTP error missing'); }
            $cases++;
        }
    }
    $queue = false;
    $CFG->revert_TL_47193_until_t21 = false;
    \core\hook\email_to_user_inspect_outgoing_mail::$cancel = true;
    \core\mail\mailer::$sends = 0;
    \local_maillog\helper::$logs = [];
    check(email_to_user($user, $from, 'Subject', 'Body') === false, 'Cancellation should fail');
    check(\core\mail\mailer::$sends === 0, 'Cancelled mail was sent');
    check(count(\local_maillog\helper::$logs) === 1 && \local_maillog\helper::$logs[0][1] === 'Simulated cancellation', 'Cancellation log missing');
    echo ($cases + 1) . " cases passed; no mail sent.\n";
}
