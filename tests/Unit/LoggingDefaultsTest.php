<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

// Without any LOG_* variable the app must not log at debug level (SQL and request data) or
// into one file that grows forever. Reads config/logging.php directly, so a local .env cannot
// influence the result.
class LoggingDefaultsTest extends TestCase
{
    public function test_channels_default_to_warning_level_when_log_level_env_is_unset(): void
    {
        $config = $this->rawConfigWithoutLogEnv();

        foreach (['single', 'daily', 'stderr', 'syslog', 'errorlog'] as $channel) {
            $this->assertSame(
                'warning',
                $config['channels'][$channel]['level'],
                "logging.channels.{$channel}.level must default to 'warning', not Laravel's stock 'debug'"
            );
        }
    }

    public function test_daily_channel_retains_a_bounded_number_of_days(): void
    {
        $config = $this->rawConfigWithoutLogEnv();

        $this->assertSame(14, $config['channels']['daily']['days']);
    }

    public function test_stack_defaults_to_a_rotated_channel_not_the_unbounded_single_file(): void
    {
        $config = $this->rawConfigWithoutLogEnv();

        $this->assertSame(['daily'], $config['channels']['stack']['channels']);
    }

    /** @return array<string, mixed> */
    private function rawConfigWithoutLogEnv(): array
    {
        $keys = ['LOG_LEVEL', 'LOG_STACK', 'LOG_DAILY_DAYS'];
        $originals = [];

        foreach ($keys as $key) {
            $originals[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }

        try {
            return require config_path('logging.php');
        } finally {
            foreach ($originals as $key => $value) {
                if ($value === false) {
                    continue;
                }
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }
}
