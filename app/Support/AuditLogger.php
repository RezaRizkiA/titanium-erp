<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

class AuditLogger
{
    /** @var list<string> */
    private const SENSITIVE_KEYS = ['password', 'remember_token'];

    public static function bootForensicTap(): void
    {
        Activity::saving(function (Activity $activity): void {
            $properties = $activity->properties?->toArray() ?? [];

            if (app()->bound('request') && (! app()->runningInConsole() || app()->runningUnitTests())) {
                $request = request();
                $properties['ip_address'] ??= $request->ip();
                $properties['user_agent'] ??= $request->userAgent();
            }

            $activity->properties = collect(self::stripSensitiveKeys($properties));

            if ($activity->attribute_changes !== null) {
                $changes = $activity->attribute_changes->toArray();
                $activity->attribute_changes = collect(self::stripSensitiveKeys($changes));
            }
        });
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>  $attributeChanges
     */
    public static function record(
        string $logName,
        string $event,
        string $description,
        ?Model $subject = null,
        array $properties = [],
        ?Model $causer = null,
        array $attributeChanges = [],
    ): void {
        $logger = activity($logName)->event($event);

        if ($subject !== null) {
            $logger->performedOn($subject);
        }

        if ($causer !== null) {
            $logger->causedBy($causer);
        }

        if ($properties !== []) {
            $logger->withProperties(self::stripSensitiveKeys($properties));
        }

        if ($attributeChanges !== []) {
            $logger->withChanges(self::stripSensitiveKeys($attributeChanges));
        }

        $logger->log($description);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function stripSensitiveKeys(array $data): array
    {
        foreach (self::SENSITIVE_KEYS as $key) {
            unset($data[$key]);
        }

        foreach (['attributes', 'old'] as $bucket) {
            if (isset($data[$bucket]) && is_array($data[$bucket])) {
                foreach (self::SENSITIVE_KEYS as $key) {
                    unset($data[$bucket][$key]);
                }
            }
        }

        return $data;
    }
}
