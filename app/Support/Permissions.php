<?php

namespace App\Support;

/**
 * What the owner can let one person do on top of the member role, for example
 * HR reading everyone's attendance. Owners have all of it, and admins all but OWNER_GIVES.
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

    /** In OWNER_GIVES: whoever has it puts documents into records without anyone looking, so the owner names them. */
    public const EMPLOYEES_APPROVE = 'employees.approve';

    public const PAYROLL_VIEW = 'payroll.view';

    public const PAYROLL_MANAGE = 'payroll.manage';

    public const PAYROLL_APPROVE = 'payroll.approve';

    public const PAYROLL_EXPORT = 'payroll.export';

    public const PAYROLL_SETUP = 'payroll.setup';

    public const PAYROLL_REQUESTS = 'payroll.requests';

    /** Not in OWNER_GIVES: admins have it. It shows one deduction at a time, and no salary. */
    public const PAYROLL_DEDUCTIONS = 'payroll.deductions';

    public const ASSETS_VIEW = 'assets.view';

    public const ASSETS_MANAGE = 'assets.manage';

    public const ASSETS_ASSIGN = 'assets.assign';

    public const ASSETS_PASSES = 'assets.passes';

    public const ASSETS_PRICES = 'assets.prices';

    public const ASSETS_SETUP = 'assets.setup';

    public const SUPPLIES_VIEW = 'supplies.view';

    public const SUPPLIES_PAY = 'supplies.pay';

    public const SUPPLIES_ISSUE = 'supplies.issue';

    public const SUPPLIES_SETUP = 'supplies.setup';

    public const HR_DASHBOARD = 'hr.dashboard';

    public const HR_LETTERS = 'hr.letters';

    public const HR_OFFBOARDING = 'hr.offboarding';

    public const HR_SETUP = 'hr.setup';

    public const RECRUITMENT_VIEW = 'recruitment.view';

    public const RECRUITMENT_MANAGE = 'recruitment.manage';

    /** In OWNER_GIVES: what the company offers someone is what they will earn. */
    public const RECRUITMENT_OFFERS = 'recruitment.offers';

    public const RECRUITMENT_SETUP = 'recruitment.setup';

    /** Only asked for when the company lets chosen people post. */
    public const FEED_POST = 'feed.post';

    public const FEED_MODERATE = 'feed.moderate';

    public const FEED_SETUP = 'feed.setup';

    public const CHAT_MODERATE = 'chat.moderate';

    public const WORKSPACE_MANAGE = 'workspace.manage';

    /**
     * An admin does not have these by being one: what everybody earns is told only to those the owner
     * names, and so is who approves the documents people hand in. They can be given to an admin as well
     * as to a member.
     */
    public const OWNER_GIVES = [
        self::EMPLOYEES_APPROVE,
        self::PAYROLL_VIEW,
        self::PAYROLL_MANAGE,
        self::PAYROLL_APPROVE,
        self::PAYROLL_EXPORT,
        self::PAYROLL_SETUP,
        self::PAYROLL_REQUESTS,
        self::RECRUITMENT_OFFERS,
    ];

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
        ...self::OWNER_GIVES,
        self::PAYROLL_DEDUCTIONS,
        self::ASSETS_VIEW,
        self::ASSETS_MANAGE,
        self::ASSETS_ASSIGN,
        self::ASSETS_PASSES,
        self::ASSETS_PRICES,
        self::ASSETS_SETUP,
        self::SUPPLIES_VIEW,
        self::SUPPLIES_PAY,
        self::SUPPLIES_ISSUE,
        self::SUPPLIES_SETUP,
        self::HR_DASHBOARD,
        self::HR_LETTERS,
        self::HR_OFFBOARDING,
        self::HR_SETUP,
        self::RECRUITMENT_VIEW,
        self::RECRUITMENT_MANAGE,
        self::RECRUITMENT_SETUP,
        self::FEED_POST,
        self::FEED_MODERATE,
        self::FEED_SETUP,
        self::CHAT_MODERATE,
        self::WORKSPACE_MANAGE,
    ];

    /** These make no sense, or leak the same thing, without the one they point at. */
    private const NEEDS = [
        self::ATTENDANCE_EXPORT => self::ATTENDANCE_VIEW,
        self::ATTENDANCE_CORRECT => self::ATTENDANCE_VIEW,
        self::EMPLOYEES_EDIT => self::EMPLOYEES_VIEW,
        self::EMPLOYEES_DOCUMENTS => self::EMPLOYEES_VIEW,
        self::PAYROLL_MANAGE => self::PAYROLL_VIEW,
        self::PAYROLL_APPROVE => self::PAYROLL_VIEW,
        self::PAYROLL_EXPORT => self::PAYROLL_VIEW,
        self::PAYROLL_SETUP => self::PAYROLL_VIEW,
        self::ASSETS_MANAGE => self::ASSETS_VIEW,
        self::ASSETS_ASSIGN => self::ASSETS_VIEW,
        self::ASSETS_PASSES => self::ASSETS_VIEW,
        self::ASSETS_PRICES => self::ASSETS_VIEW,
        self::SUPPLIES_PAY => self::SUPPLIES_VIEW,
        self::SUPPLIES_ISSUE => self::SUPPLIES_VIEW,
        // Both are made from what the employee record says.
        self::HR_LETTERS => self::EMPLOYEES_VIEW,
        self::HR_OFFBOARDING => self::EMPLOYEES_VIEW,
        self::RECRUITMENT_MANAGE => self::RECRUITMENT_VIEW,
        self::RECRUITMENT_OFFERS => self::RECRUITMENT_VIEW,
    ];

    /**
     * What can be given to someone with this role: for an admin, only what the role does not bring.
     *
     * @return list<string>
     */
    public static function givenTo(string $role): array
    {
        return $role === 'admin' ? self::OWNER_GIVES : self::ALL;
    }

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
