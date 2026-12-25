<?php

namespace App\Support;

/**
 * What the owner can let one person do on top of the member role, for example
 * HR reading everyone's attendance. Owners and admins already have all of it.
 *
 * Billing, office tokens, the office place rule, the Ably key, roles and these
 * permissions themselves are the owner's and are not in the list on purpose.
 * resources/js/lib/permissions.js has the words people see; change both.
 */
final class Permissions
{
    public const ATTENDANCE_VIEW = 'attendance.view';

    public const ATTENDANCE_EXPORT = 'attendance.export';

    public const ATTENDANCE_CORRECT = 'attendance.correct';

    public const ATTENDANCE_SETUP = 'attendance.setup';

    public const TIMESHEETS_MANAGE = 'timesheets.manage';

    public const SCHEDULE_MANAGE = 'schedule.manage';

    public const LEAVE_MANAGE = 'leave.manage';

    public const PEOPLE_INVITE = 'people.invite';

    public const PEOPLE_REMOVE = 'people.remove';

    public const EMPLOYEES_VIEW = 'employees.view';

    public const EMPLOYEES_EDIT = 'employees.edit';

    public const EMPLOYEES_DOCUMENTS = 'employees.documents';

    public const CHAT_MODERATE = 'chat.moderate';

    public const WORKSPACE_MANAGE = 'workspace.manage';

    public const ALL = [
        self::ATTENDANCE_VIEW,
        self::ATTENDANCE_EXPORT,
        self::ATTENDANCE_CORRECT,
        self::ATTENDANCE_SETUP,
        self::TIMESHEETS_MANAGE,
        self::SCHEDULE_MANAGE,
        self::LEAVE_MANAGE,
        self::PEOPLE_INVITE,
        self::PEOPLE_REMOVE,
        self::EMPLOYEES_VIEW,
        self::EMPLOYEES_EDIT,
        self::EMPLOYEES_DOCUMENTS,
        self::CHAT_MODERATE,
        self::WORKSPACE_MANAGE,
    ];

    /** These make no sense, or leak the same thing, without the one they point at. */
    private const NEEDS = [
        self::ATTENDANCE_EXPORT => self::ATTENDANCE_VIEW,
        self::ATTENDANCE_CORRECT => self::ATTENDANCE_VIEW,
        self::EMPLOYEES_EDIT => self::EMPLOYEES_VIEW,
        self::EMPLOYEES_DOCUMENTS => self::EMPLOYEES_VIEW,
    ];

    /**
     * Known permissions only, once each, in the order above, with what they need added.
     *
     * @param  array<int, mixed>|null  $permissions
     * @return array<int, string>
     */
    public static function normalize(?array $permissions): array
    {
        $chosen = $permissions ?? [];

        foreach (self::NEEDS as $permission => $needed) {
            if (in_array($permission, $chosen, true)) {
                $chosen[] = $needed;
            }
        }

        return array_values(array_filter(self::ALL, fn (string $permission) => in_array($permission, $chosen, true)));
    }
}
