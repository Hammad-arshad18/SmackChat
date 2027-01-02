<?php

use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\AssetSettingsController;
use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\AssistantSettingsController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\CandidateController;
use App\Http\Controllers\Api\ChannelController;
use App\Http\Controllers\Api\ConnectorController;
use App\Http\Controllers\Api\DepartureController;
use App\Http\Controllers\Api\E2eController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\FeedCommentController;
use App\Http\Controllers\Api\FeedController;
use App\Http\Controllers\Api\FeedFileController;
use App\Http\Controllers\Api\FeedScheduleController;
use App\Http\Controllers\Api\FeedSettingsController;
use App\Http\Controllers\Api\GatePassController;
use App\Http\Controllers\Api\HrController;
use App\Http\Controllers\Api\HrSettingsController;
use App\Http\Controllers\Api\InterviewController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\JobApplicationController;
use App\Http\Controllers\Api\JobOpeningController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\LeaveSettingsController;
use App\Http\Controllers\Api\LetterController;
use App\Http\Controllers\Api\MachineAccessController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MobileAuthController;
use App\Http\Controllers\Api\MobileServerController;
use App\Http\Controllers\Api\MyPayController;
use App\Http\Controllers\Api\NativePushController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\OfferAnswerController;
use App\Http\Controllers\Api\OfficeController;
use App\Http\Controllers\Api\PayRequestsController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\PayrollSettingsController;
use App\Http\Controllers\Api\PayslipDesignController;
use App\Http\Controllers\Api\PayTermsController;
use App\Http\Controllers\Api\PollController;
use App\Http\Controllers\Api\PushController;
use App\Http\Controllers\Api\RealtimeController;
use App\Http\Controllers\Api\RealtimeSettingsController;
use App\Http\Controllers\Api\RecruitmentAssistController;
use App\Http\Controllers\Api\RecruitmentSettingsController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\StorageSettingsController;
use App\Http\Controllers\Api\SupplyRequestController;
use App\Http\Controllers\Api\SupplySettingsController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:6,1');
Route::post('/register/verify', [AuthController::class, 'verifyRegistration'])->middleware('throttle:12,1');
Route::post('/register/resend', [AuthController::class, 'resendRegistrationCode'])->middleware('throttle:6,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:6,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:6,1');
Route::get('/invitations/{token}', [InvitationController::class, 'show']);
Route::post('/invitations/{token}/accept', [InvitationController::class, 'accept']);
// A candidate answers an offer with the link from the email. They have no account, so the link is all there is.
Route::get('/offers/{token}', [OfferAnswerController::class, 'show'])->middleware('throttle:login');
Route::post('/offers/{token}', [OfferAnswerController::class, 'store'])->middleware('throttle:login');

// Native app: same checks as the routes above, but a bearer token instead of
// a cookie session. Registration starts at /register like the browser.
Route::get('/mobile/server', MobileServerController::class)->middleware('throttle:60,1');
Route::post('/mobile/login', [MobileAuthController::class, 'login'])->middleware('throttle:login');
Route::post('/mobile/register/verify', [MobileAuthController::class, 'verifyRegistration'])->middleware('throttle:12,1');
Route::post('/mobile/invitations/{token}/accept', [MobileAuthController::class, 'acceptInvitation']);

// The SmackChat Connector in an office. Its token is not a sign-in and opens nothing else.
Route::prefix('connector')->middleware(['connector', 'throttle:connector'])->group(function () {
    Route::post('/hello', [ConnectorController::class, 'hello']);
    Route::put('/terminals', [ConnectorController::class, 'terminals']);
    Route::put('/employees', [ConnectorController::class, 'employees']);
    Route::post('/punches', [ConnectorController::class, 'punches']);
    Route::put('/import', [ConnectorController::class, 'import']);
    Route::post('/heartbeat', [ConnectorController::class, 'heartbeat']);
    Route::put('/departments', [ConnectorController::class, 'departments']);
    Route::post('/commands/claim', [ConnectorController::class, 'claim']);
    Route::post('/commands/{command}/result', [ConnectorController::class, 'finish'])->whereNumber('command');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/mobile/logout', [MobileAuthController::class, 'logout']);
    Route::post('/e2e/devices', [E2eController::class, 'device'])->middleware('throttle:e2e');
    Route::get('/e2e/vault', [E2eController::class, 'showVault']);
    Route::put('/e2e/vault', [E2eController::class, 'updateVault'])->middleware('throttle:e2e');
    Route::get('/e2e/vault/channels/{channel}', [E2eController::class, 'showBackup'])->whereNumber('channel');
    Route::put('/e2e/vault/channels', [E2eController::class, 'updateBackups'])->middleware('throttle:e2e');
    Route::get('/me', [AuthController::class, 'me']);
    Route::patch('/me', [AuthController::class, 'updateProfile']);
    Route::get('/me/export', [AuthController::class, 'export'])->middleware('throttle:exports');
    Route::delete('/me', [AuthController::class, 'destroy']);
    Route::post('/me/avatar', [AuthController::class, 'updateAvatar']);
    Route::delete('/me/avatar', [AuthController::class, 'destroyAvatar']);
    Route::get('/avatars/{user}', [AuthController::class, 'avatar']);
    Route::post('/heartbeat', [AuthController::class, 'heartbeat'])->middleware('throttle:heartbeat');
    Route::get('/realtime/token', [RealtimeController::class, 'token']);
    Route::get('/push/key', [PushController::class, 'key']);
    Route::put('/push/subscription', [PushController::class, 'store']);
    Route::delete('/push/subscription', [PushController::class, 'destroy']);
    Route::post('/push/test', [PushController::class, 'test'])->middleware('throttle:push-test');
    Route::put('/push/native', [NativePushController::class, 'store'])->middleware('throttle:push');
    Route::delete('/push/native', [NativePushController::class, 'destroy']);
    Route::post('/push/native/test', [NativePushController::class, 'test'])->middleware('throttle:push-test');
    Route::get('/attachments/{attachment}', [AttachmentController::class, 'show'])->middleware('throttle:attachments');
    Route::get('/attachments/{attachment}/link', [AttachmentController::class, 'link'])->middleware('throttle:attachments');
    Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy'])->middleware('throttle:messages');

    Route::get('/workspaces', [WorkspaceController::class, 'index']);
    Route::post('/workspaces', [WorkspaceController::class, 'store'])->middleware('throttle:presence');

    Route::prefix('workspaces/{workspace}')->middleware('workspace')->group(function () {
        Route::get('/', [WorkspaceController::class, 'show']);
        Route::patch('/', [WorkspaceController::class, 'update']);
        Route::get('/logo', [WorkspaceController::class, 'logo']);
        Route::post('/logo', [WorkspaceController::class, 'updateLogo']);
        Route::delete('/logo', [WorkspaceController::class, 'destroyLogo']);
        Route::get('/audit', [AuditController::class, 'index']);
        Route::put('/realtime', [RealtimeSettingsController::class, 'update']);
        Route::delete('/realtime', [RealtimeSettingsController::class, 'destroy']);
        Route::get('/storage', [StorageSettingsController::class, 'show']);
        Route::put('/storage', [StorageSettingsController::class, 'update'])->middleware('throttle:uploads');
        Route::delete('/storage', [StorageSettingsController::class, 'destroy'])->middleware('throttle:uploads');
        Route::post('/storage/browser-check', [StorageSettingsController::class, 'startBrowserCheck'])->middleware('throttle:uploads');
        Route::put('/storage/browser-check', [StorageSettingsController::class, 'finishBrowserCheck'])->middleware('throttle:uploads');

        Route::get('/assistant/settings', [AssistantSettingsController::class, 'show']);
        Route::put('/assistant/settings', [AssistantSettingsController::class, 'update'])->middleware('throttle:assistant');
        Route::delete('/assistant/settings/keys/{provider}', [AssistantSettingsController::class, 'destroyKey'])->middleware('throttle:assistant');
        Route::get('/assistant', [AssistantController::class, 'index']);
        Route::post('/assistant/messages', [AssistantController::class, 'store'])->middleware('throttle:assistant');
        Route::get('/assistant/conversations/{conversation}', [AssistantController::class, 'show']);
        Route::delete('/assistant/conversations/{conversation}', [AssistantController::class, 'destroy'])->middleware('throttle:presence');
        Route::post('/assistant/actions/{action}/confirm', [AssistantController::class, 'confirm'])->middleware('throttle:presence');
        Route::post('/assistant/actions/{action}/cancel', [AssistantController::class, 'cancel'])->middleware('throttle:presence');
        Route::post('/assistant/actions/{action}/result', [AssistantController::class, 'result'])->middleware('throttle:messages');

        Route::get('/calls/active', [CallController::class, 'active']);
        Route::post('/calls', [CallController::class, 'store'])->middleware('throttle:calls');
        Route::get('/calls/{call}', [CallController::class, 'show'])->whereNumber('call');
        Route::post('/calls/{call}/join', [CallController::class, 'join'])->whereNumber('call')->middleware('throttle:calls');
        Route::post('/calls/{call}/leave', [CallController::class, 'leave'])->whereNumber('call');
        Route::post('/calls/{call}/decline', [CallController::class, 'decline'])->whereNumber('call')->middleware('throttle:calls');
        Route::post('/calls/{call}/signal', [CallController::class, 'signal'])->whereNumber('call')->middleware('throttle:call-signals');
        Route::get('/calls/{call}/signals', [CallController::class, 'signals'])->whereNumber('call')->middleware('throttle:call-signals');

        Route::get('/members', [MemberController::class, 'index']);
        Route::get('/members/elsewhere', [MemberController::class, 'elsewhere']);
        Route::post('/members', [MemberController::class, 'add'])->middleware('throttle:presence');
        Route::post('/invitations', [MemberController::class, 'invite'])->middleware('throttle:presence');
        Route::delete('/invitations/{invitation}', [MemberController::class, 'revokeInvitation']);
        Route::patch('/members/{user}', [MemberController::class, 'updateRole']);
        Route::put('/members/{user}/permissions', [MemberController::class, 'updatePermissions'])->middleware('throttle:presence');
        Route::delete('/members/{user}', [MemberController::class, 'destroy']);
        Route::post('/members/{user}/password-reset', [MemberController::class, 'resetPassword'])->middleware('throttle:presence');
        Route::delete('/members/{user}/access', [MemberController::class, 'revokeAccess'])->middleware('throttle:presence');
        Route::put('/members/{user}/access', [MemberController::class, 'restoreAccess'])->middleware('throttle:presence');

        Route::get('/employees', [EmployeeController::class, 'index']);
        Route::get('/employees/{user}', [EmployeeController::class, 'show'])->whereNumber('user');
        Route::put('/employees/{user}', [EmployeeController::class, 'update'])->whereNumber('user')->middleware('throttle:presence');
        Route::post('/employees/{user}/photo', [EmployeeController::class, 'updatePhoto'])->whereNumber('user')->middleware('throttle:uploads');
        Route::delete('/employees/{user}/photo', [EmployeeController::class, 'destroyPhoto'])->whereNumber('user')->middleware('throttle:uploads');
        Route::post('/employees/{user}/documents', [EmployeeController::class, 'storeDocument'])->whereNumber('user')->middleware('throttle:documents');
        Route::post('/employees/{user}/documents/{document}/decide', [EmployeeController::class, 'decideDocument'])->whereNumber(['user', 'document'])->middleware('throttle:documents');
        Route::get('/employees/{user}/documents/{document}', [EmployeeController::class, 'showDocument'])->whereNumber(['user', 'document'])->middleware('throttle:attachments');
        Route::delete('/employees/{user}/documents/{document}', [EmployeeController::class, 'destroyDocument'])->whereNumber(['user', 'document'])->middleware('throttle:documents');

        Route::get('/channels', [ChannelController::class, 'index']);
        Route::post('/channels', [ChannelController::class, 'store'])->middleware('throttle:presence');
        Route::post('/channels/read-all', [ChannelController::class, 'markAllRead']);
        Route::patch('/channels/{channel}', [ChannelController::class, 'update']);
        Route::put('/channels/{channel}/members', [ChannelController::class, 'syncMembers']);
        Route::put('/channels/{channel}/posting', [ChannelController::class, 'updatePosting'])->middleware('throttle:presence');
        Route::post('/channels/{channel}/read', [ChannelController::class, 'markRead']);
        Route::post('/dms', [ChannelController::class, 'direct'])->middleware('throttle:presence');
        Route::get('/keys', [E2eController::class, 'index']);
        Route::get('/channels/{channel}/keys', [E2eController::class, 'show']);
        Route::put('/channels/{channel}/keys', [E2eController::class, 'update']);

        Route::get('/search', [MessageController::class, 'search'])->middleware('throttle:search');

        Route::get('/channels/{channel}/messages', [MessageController::class, 'index']);
        Route::post('/channels/{channel}/messages', [MessageController::class, 'store'])->middleware('throttle:messages');
        Route::post('/channels/{channel}/attachments', [AttachmentController::class, 'store'])->middleware('throttle:uploads');
        Route::post('/channels/{channel}/attachments/copies', [AttachmentController::class, 'copy'])->middleware('throttle:uploads');
        Route::post('/channels/{channel}/attachments/uploads', [AttachmentController::class, 'issue'])->middleware('throttle:uploads');
        Route::post('/channels/{channel}/attachments/uploads/{upload}', [AttachmentController::class, 'confirm'])->middleware('throttle:messages');
        Route::delete('/channels/{channel}/attachments/uploads/{upload}', [AttachmentController::class, 'cancel'])->middleware('throttle:messages');
        Route::patch('/messages/{message}', [MessageController::class, 'update'])->middleware('throttle:messages');
        Route::delete('/messages/{message}', [MessageController::class, 'destroy'])->middleware('throttle:messages');
        Route::post('/messages/{message}/reactions', [MessageController::class, 'react'])->middleware('throttle:messages');
        Route::get('/messages/{message}/poll/votes', [PollController::class, 'votes'])->middleware('throttle:messages');
        Route::put('/messages/{message}/poll/votes', [PollController::class, 'vote'])->middleware('throttle:messages');
        Route::post('/messages/{message}/poll/options', [PollController::class, 'addOption'])->middleware('throttle:messages');
        Route::post('/messages/{message}/poll/close', [PollController::class, 'close'])->middleware('throttle:messages');

        Route::get('/schedule', [ScheduleController::class, 'show']);
        Route::put('/schedule', [ScheduleController::class, 'update'])->middleware('throttle:presence');
        Route::post('/holidays', [ScheduleController::class, 'storeHoliday']);
        Route::delete('/holidays/{holiday}', [ScheduleController::class, 'destroyHoliday']);
        Route::post('/special-hours', [ScheduleController::class, 'storeSpecialHours'])->middleware('throttle:presence');
        Route::put('/special-hours/{hours}', [ScheduleController::class, 'updateSpecialHours'])->whereNumber('hours')->middleware('throttle:presence');
        Route::delete('/special-hours/{hours}', [ScheduleController::class, 'destroySpecialHours'])->whereNumber('hours')->middleware('throttle:presence');

        Route::get('/leave', [LeaveController::class, 'index']);
        Route::get('/leave/balances', [LeaveController::class, 'balances']);
        Route::post('/leave/preview', [LeaveController::class, 'preview'])->middleware('throttle:messages');
        Route::post('/leave/requests', [LeaveController::class, 'store'])->middleware('throttle:presence');
        Route::post('/leave/requests/{leaveRequest}/decide', [LeaveController::class, 'decide'])->whereNumber('leaveRequest')->middleware('throttle:presence');
        Route::post('/leave/requests/{leaveRequest}/cancel', [LeaveController::class, 'cancel'])->whereNumber('leaveRequest')->middleware('throttle:presence');
        Route::get('/leave/settings', [LeaveSettingsController::class, 'index']);
        Route::post('/leave/types', [LeaveSettingsController::class, 'store'])->middleware('throttle:presence');
        Route::put('/leave/types/{type}', [LeaveSettingsController::class, 'update'])->whereNumber('type')->middleware('throttle:presence');
        Route::delete('/leave/types/{type}', [LeaveSettingsController::class, 'destroy'])->whereNumber('type')->middleware('throttle:presence');
        Route::put('/leave/approver', [LeaveSettingsController::class, 'updateApprover'])->middleware('throttle:presence');
        Route::put('/members/{user}/leave-approver', [LeaveSettingsController::class, 'updateMemberApprover'])->whereNumber('user')->middleware('throttle:presence');
        Route::put('/members/{user}/leave-quotas/{type}', [LeaveSettingsController::class, 'updateQuota'])->whereNumber(['user', 'type'])->middleware('throttle:presence');

        Route::get('/offices', [OfficeController::class, 'index']);
        Route::post('/offices', [OfficeController::class, 'store'])->middleware('throttle:presence');
        Route::patch('/offices/{office}', [OfficeController::class, 'update'])->middleware('throttle:presence');
        Route::delete('/offices/{office}', [OfficeController::class, 'destroy'])->middleware('throttle:presence');
        Route::post('/offices/{office}/token', [OfficeController::class, 'issueToken'])->middleware('throttle:presence');
        Route::delete('/offices/{office}/token', [OfficeController::class, 'cancelToken'])->middleware('throttle:presence');
        Route::post('/offices/{office}/new-computer', [OfficeController::class, 'allowNewComputer'])->middleware('throttle:presence');
        Route::put('/members/{user}/office', [OfficeController::class, 'placeMember'])->middleware('throttle:presence');
        Route::get('/members/{user}/machine', [MachineAccessController::class, 'show'])->whereNumber('user');
        Route::post('/members/{user}/machine', [MachineAccessController::class, 'store'])->whereNumber('user')->middleware('throttle:presence');
        Route::put('/members/{user}/machine/offices', [MachineAccessController::class, 'updateOffices'])->whereNumber('user')->middleware('throttle:presence');
        Route::post('/attendance/changes/{command}/retry', [MachineAccessController::class, 'retry'])->whereNumber('command')->middleware('throttle:presence');
        Route::get('/attendance/employees', [OfficeController::class, 'employees']);
        Route::delete('/attendance/employees/{identity}/machine', [MachineAccessController::class, 'takeOff'])->whereNumber('identity')->middleware('throttle:messages');
        Route::put('/attendance/employees/{identity}/machine', [MachineAccessController::class, 'putBack'])->whereNumber('identity')->middleware('throttle:messages');
        Route::put('/attendance/employees/{identity}', [OfficeController::class, 'matchEmployee'])->whereNumber('identity')->middleware('throttle:messages');

        Route::put('/attendance/days/{day}', [AttendanceController::class, 'correct'])->whereNumber('day')->middleware('throttle:presence');
        Route::post('/attendance/days/{day}/review', [AttendanceController::class, 'review'])->whereNumber('day')->middleware('throttle:presence');
        Route::get('/attendance/days/{day}', [AttendanceController::class, 'show'])->whereNumber('day');
        Route::get('/attendance/days/{day}/touches', [AttendanceController::class, 'touches'])->whereNumber('day');
        Route::get('/attendance/today', [AttendanceController::class, 'today']);
        Route::get('/attendance/floor', [AttendanceController::class, 'floor']);
        Route::post('/attendance/punch', [AttendanceController::class, 'punch'])->middleware('throttle:presence');
        Route::get('/attendance', [AttendanceController::class, 'month']);
        Route::get('/attendance/ledger', [AttendanceController::class, 'ledger']);
        Route::get('/attendance/summary', [AttendanceController::class, 'summary']);
        Route::get('/attendance/former', [AttendanceController::class, 'former']);
        Route::get('/attendance/export', [AttendanceController::class, 'export'])->middleware('throttle:exports');
        Route::get('/attendance/export/machine', [AttendanceController::class, 'machineExport'])->middleware('throttle:exports');
        Route::get('/attendance/export/time-card', [AttendanceController::class, 'timeCardExport'])->middleware('throttle:exports');

        Route::prefix('payroll')->group(function () {
            Route::get('/settings', [PayrollSettingsController::class, 'show']);
            Route::put('/settings', [PayrollSettingsController::class, 'update'])->middleware('throttle:presence');
            Route::post('/schedules', [PayrollSettingsController::class, 'storeSchedule'])->middleware('throttle:presence');
            Route::put('/schedules/{schedule}', [PayrollSettingsController::class, 'updateSchedule'])->whereNumber('schedule')->middleware('throttle:presence');
            Route::delete('/schedules/{schedule}', [PayrollSettingsController::class, 'destroySchedule'])->whereNumber('schedule')->middleware('throttle:presence');
            Route::post('/items', [PayrollSettingsController::class, 'storeItem'])->middleware('throttle:presence');
            Route::put('/items/order', [PayrollSettingsController::class, 'orderItems'])->middleware('throttle:presence');
            Route::put('/items/{item}', [PayrollSettingsController::class, 'updateItem'])->whereNumber('item')->middleware('throttle:presence');
            Route::delete('/items/{item}', [PayrollSettingsController::class, 'destroyItem'])->whereNumber('item')->middleware('throttle:presence');

            Route::get('/designs', [PayslipDesignController::class, 'show']);
            Route::post('/designs', [PayslipDesignController::class, 'store'])->middleware('throttle:uploads');
            Route::post('/designs/{design}/ask', [PayslipDesignController::class, 'ask'])->whereNumber('design')->middleware('throttle:assistant');
            Route::post('/designs/{design}/preview', [PayslipDesignController::class, 'preview'])->whereNumber('design')->middleware('throttle:messages');
            Route::post('/designs/{design}/use', [PayslipDesignController::class, 'activate'])->whereNumber('design')->middleware('throttle:presence');
            Route::delete('/designs/{design}', [PayslipDesignController::class, 'destroy'])->whereNumber('design')->middleware('throttle:presence');

            Route::get('/people', [PayTermsController::class, 'index']);
            Route::get('/people/{user}', [PayTermsController::class, 'show'])->whereNumber('user');
            Route::post('/people/{user}/terms', [PayTermsController::class, 'storeTerms'])->whereNumber('user')->middleware('throttle:messages');
            Route::delete('/people/{user}/terms/{term}', [PayTermsController::class, 'destroyTerms'])->whereNumber(['user', 'term'])->middleware('throttle:presence');
            Route::put('/people/{user}/account', [PayTermsController::class, 'updateAccount'])->whereNumber('user')->middleware('throttle:messages');

            Route::get('/runs', [PayrollController::class, 'index']);
            Route::post('/runs', [PayrollController::class, 'store'])->middleware('throttle:presence');
            Route::get('/runs/{payroll}', [PayrollController::class, 'show']);
            Route::put('/runs/{payroll}', [PayrollController::class, 'update'])->middleware('throttle:messages');
            Route::put('/runs/{payroll}/slips/{slip}', [PayrollController::class, 'updateSlip'])->whereNumber('slip')->middleware('throttle:messages');
            Route::post('/runs/{payroll}/slips/{slip}/agree', [PayrollController::class, 'agree'])->whereNumber('slip')->middleware('throttle:messages');
            Route::post('/runs/{payroll}/deductions/{adjustment}/withdraw', [PayrollController::class, 'withdrawDeduction'])->whereNumber('adjustment')->middleware('throttle:presence');
            Route::post('/deductions/{adjustment}/decide', [PayrollController::class, 'decideDeduction'])->whereNumber('adjustment')->middleware('throttle:presence');
            Route::post('/runs/{payroll}/entries', [PayrollController::class, 'storeEntry'])->middleware('throttle:messages');
            Route::delete('/runs/{payroll}/entries/{entry}', [PayrollController::class, 'destroyEntry'])->whereNumber('entry')->middleware('throttle:messages');
            Route::get('/runs/{payroll}/corrections', [PayrollController::class, 'corrections']);
            Route::post('/runs/{payroll}/submit', [PayrollController::class, 'submit'])->middleware('throttle:presence');
            Route::post('/runs/{payroll}/approve', [PayrollController::class, 'approve'])->middleware('throttle:presence');
            Route::post('/runs/{payroll}/send-back', [PayrollController::class, 'sendBack'])->middleware('throttle:presence');
            Route::post('/runs/{payroll}/reopen', [PayrollController::class, 'reopen'])->middleware('throttle:presence');
            Route::post('/runs/{payroll}/cancel', [PayrollController::class, 'cancel'])->middleware('throttle:presence');
            Route::post('/runs/{payroll}/pay', [PayrollController::class, 'pay'])->middleware('throttle:presence');
            Route::get('/runs/{payroll}/export', [PayrollController::class, 'export'])->middleware('throttle:exports');
            Route::get('/runs/{payroll}/payments', [PayrollController::class, 'payments'])->middleware('throttle:exports');
            Route::get('/reports', [PayrollController::class, 'report']);
            Route::get('/reports/export', [PayrollController::class, 'exportReport'])->middleware('throttle:exports');

            Route::get('/requests', [PayRequestsController::class, 'index']);
            Route::post('/loans', [PayRequestsController::class, 'storeLoan'])->middleware('throttle:presence');
            Route::post('/loans/{loan}/decide', [PayRequestsController::class, 'decideLoan'])->whereNumber('loan')->middleware('throttle:presence');
            Route::post('/loans/{loan}/cancel', [PayRequestsController::class, 'cancelLoan'])->whereNumber('loan')->middleware('throttle:presence');
            Route::post('/loans/{loan}/repay', [PayRequestsController::class, 'repayLoan'])->whereNumber('loan')->middleware('throttle:presence');
            Route::post('/expenses', [PayRequestsController::class, 'storeExpense'])->middleware('throttle:uploads');
            Route::post('/expenses/{expense}/decide', [PayRequestsController::class, 'decideExpense'])->whereNumber('expense')->middleware('throttle:presence');
            Route::delete('/expenses/{expense}', [PayRequestsController::class, 'destroyExpense'])->whereNumber('expense')->middleware('throttle:presence');
            Route::get('/expenses/{expense}/receipt', [PayRequestsController::class, 'receipt'])->whereNumber('expense')->middleware('throttle:attachments');

            Route::get('/mine', [MyPayController::class, 'show']);
            Route::get('/payslips/{payslip}', [MyPayController::class, 'slip']);
            Route::get('/payslips/{payslip}/pdf', [MyPayController::class, 'pdf'])->middleware('throttle:attachments');
        });

        Route::get('/assets', [AssetController::class, 'index']);
        Route::post('/assets', [AssetController::class, 'store'])->middleware('throttle:messages');
        Route::get('/assets/options', [AssetController::class, 'options']);
        Route::get('/assets/settings', [AssetSettingsController::class, 'show']);
        Route::put('/assets/settings', [AssetSettingsController::class, 'update'])->middleware('throttle:presence');
        Route::get('/assets/mine', [AssetController::class, 'mine']);
        Route::get('/assets/{asset}', [AssetController::class, 'show']);
        Route::put('/assets/{asset}', [AssetController::class, 'update'])->middleware('throttle:messages');
        Route::delete('/assets/{asset}', [AssetController::class, 'destroy'])->middleware('throttle:presence');
        Route::post('/assets/{asset}/give', [AssetController::class, 'give'])->middleware('throttle:messages');
        Route::post('/assets/{asset}/take-back', [AssetController::class, 'takeBack'])->middleware('throttle:messages');
        Route::post('/assets/{asset}/problem', [AssetController::class, 'report'])->middleware('throttle:uploads');
        Route::delete('/assets/{asset}/problem', [AssetController::class, 'solve'])->middleware('throttle:messages');
        Route::post('/assets/{asset}/retire', [AssetController::class, 'retire'])->middleware('throttle:messages');
        Route::post('/assets/{asset}/restore', [AssetController::class, 'restore'])->middleware('throttle:messages');
        Route::post('/assets/{asset}/files', [AssetController::class, 'storeFile'])->middleware('throttle:uploads');
        Route::get('/assets/{asset}/files/{file}', [AssetController::class, 'file'])->middleware('throttle:attachments');
        Route::delete('/assets/{asset}/files/{file}', [AssetController::class, 'destroyFile'])->middleware('throttle:uploads');
        Route::get('/members/{user}/assets', [AssetController::class, 'ofMember'])->whereNumber('user');

        Route::get('/gate-passes', [GatePassController::class, 'index']);
        Route::post('/gate-passes', [GatePassController::class, 'store'])->middleware('throttle:messages');
        Route::get('/gate-passes/{pass}', [GatePassController::class, 'show']);
        Route::put('/gate-passes/{pass}', [GatePassController::class, 'update'])->middleware('throttle:messages');
        Route::post('/gate-passes/{pass}/notes', [GatePassController::class, 'note'])->middleware('throttle:messages');
        Route::post('/gate-passes/{pass}/receive', [GatePassController::class, 'receive'])->middleware('throttle:messages');
        Route::post('/gate-passes/{pass}/cancel', [GatePassController::class, 'cancel'])->middleware('throttle:presence');
        Route::get('/gate-passes/{pass}/pdf', [GatePassController::class, 'pdf'])->middleware('throttle:attachments');

        Route::get('/approvals', [ApprovalController::class, 'index']);
        Route::get('/notices', [NoticeController::class, 'index']);
        Route::post('/notices/read', [NoticeController::class, 'read'])->middleware('throttle:messages');

        Route::put('/paper', [WorkspaceController::class, 'updatePaper'])->middleware('throttle:presence');
        Route::prefix('hr')->group(function () {
            Route::get('/settings', [HrSettingsController::class, 'show']);
            Route::put('/settings', [HrSettingsController::class, 'update'])->middleware('throttle:presence');
            Route::get('/letters/sample', [HrSettingsController::class, 'sample'])->middleware('throttle:attachments');
            Route::post('/templates', [HrSettingsController::class, 'storeTemplate'])->middleware('throttle:presence');
            Route::put('/templates/{template}', [HrSettingsController::class, 'updateTemplate'])->whereNumber('template')->middleware('throttle:presence');
            Route::delete('/templates/{template}', [HrSettingsController::class, 'destroyTemplate'])->whereNumber('template')->middleware('throttle:presence');

            Route::get('/overview', [HrController::class, 'overview']);
            Route::get('/expiries', [HrController::class, 'expiries']);
            Route::get('/gratuity', [HrController::class, 'gratuity']);
            Route::get('/gratuity/{user}', [HrController::class, 'gratuityOf'])->whereNumber('user');

            Route::get('/departures', [DepartureController::class, 'index']);
            Route::post('/departures', [DepartureController::class, 'store'])->middleware('throttle:presence');
            Route::get('/former/{person}', [DepartureController::class, 'former']);
            Route::get('/departures/{departure}', [DepartureController::class, 'show']);
            Route::put('/departures/{departure}', [DepartureController::class, 'update'])->middleware('throttle:messages');
            Route::delete('/departures/{departure}', [DepartureController::class, 'destroy'])->middleware('throttle:presence');
            Route::post('/departures/{departure}/tasks', [DepartureController::class, 'storeTask'])->middleware('throttle:messages');
            Route::put('/departures/{departure}/tasks/{task}', [DepartureController::class, 'updateTask'])->whereNumber('task')->middleware('throttle:messages');
            Route::delete('/departures/{departure}/tasks/{task}', [DepartureController::class, 'destroyTask'])->whereNumber('task')->middleware('throttle:messages');
            Route::post('/departures/{departure}/finish', [DepartureController::class, 'finish'])->middleware('throttle:presence');
            Route::post('/departures/{departure}/reopen', [DepartureController::class, 'reopen'])->middleware('throttle:presence');

            Route::get('/letters', [LetterController::class, 'index']);
            Route::post('/letters', [LetterController::class, 'store'])->middleware('throttle:messages');
            Route::post('/letters/ask', [LetterController::class, 'ask'])->middleware('throttle:presence');
            Route::post('/letters/draft', [LetterController::class, 'draft'])->middleware('throttle:messages');
            Route::post('/letters/preview', [LetterController::class, 'preview'])->middleware('throttle:attachments');
            Route::post('/letters/assist', [LetterController::class, 'assist'])->middleware('throttle:assistant');
            Route::post('/letters/{letter}/decide', [LetterController::class, 'decide'])->middleware('throttle:presence');
            Route::post('/letters/{letter}/cancel', [LetterController::class, 'cancel'])->middleware('throttle:presence');
            Route::get('/letters/{letter}/pdf', [LetterController::class, 'pdf'])->middleware('throttle:attachments');
        });

        Route::get('/supplies', [SupplyRequestController::class, 'index']);
        Route::post('/supplies', [SupplyRequestController::class, 'store'])->middleware('throttle:messages');
        Route::get('/supplies/options', [SupplyRequestController::class, 'options']);
        Route::get('/supplies/settings', [SupplySettingsController::class, 'show']);
        Route::put('/supplies/settings', [SupplySettingsController::class, 'update'])->middleware('throttle:presence');
        Route::get('/supplies/{supply}', [SupplyRequestController::class, 'show']);
        Route::post('/supplies/{supply}/decide', [SupplyRequestController::class, 'decide'])->middleware('throttle:presence');
        Route::post('/supplies/{supply}/release', [SupplyRequestController::class, 'release'])->middleware('throttle:presence');
        Route::post('/supplies/{supply}/issue', [SupplyRequestController::class, 'issue'])->middleware('throttle:presence');
        Route::post('/supplies/{supply}/receive', [SupplyRequestController::class, 'receive'])->middleware('throttle:presence');
        Route::post('/supplies/{supply}/cancel', [SupplyRequestController::class, 'cancel'])->middleware('throttle:presence');
        Route::get('/supplies/{supply}/pdf', [SupplyRequestController::class, 'pdf'])->middleware('throttle:attachments');

        Route::prefix('recruitment')->group(function () {
            Route::get('/settings', [RecruitmentSettingsController::class, 'show']);
            Route::put('/settings', [RecruitmentSettingsController::class, 'update'])->middleware('throttle:presence');
            Route::get('/options', [JobOpeningController::class, 'options']);
            Route::post('/assist', [RecruitmentAssistController::class, 'store'])->middleware('throttle:assistant');
            Route::get('/openings', [JobOpeningController::class, 'index']);
            Route::post('/openings', [JobOpeningController::class, 'store'])->middleware('throttle:presence');
            Route::get('/openings/{opening}', [JobOpeningController::class, 'show']);
            Route::put('/openings/{opening}', [JobOpeningController::class, 'update'])->middleware('throttle:presence');
            Route::post('/openings/{opening}/status', [JobOpeningController::class, 'status'])->middleware('throttle:presence');
            Route::delete('/openings/{opening}', [JobOpeningController::class, 'destroy'])->middleware('throttle:presence');
            Route::get('/candidates', [CandidateController::class, 'index'])->middleware('throttle:search');
            // Many CVs are dropped at once, and each is a candidate and a file.
            Route::post('/candidates', [CandidateController::class, 'store'])->middleware('throttle:messages');
            Route::get('/candidates/{candidate}', [CandidateController::class, 'show']);
            Route::put('/candidates/{candidate}', [CandidateController::class, 'update'])->middleware('throttle:presence');
            Route::delete('/candidates/{candidate}', [CandidateController::class, 'destroy'])->middleware('throttle:presence');
            Route::post('/candidates/{candidate}/files', [CandidateController::class, 'storeFile'])->middleware('throttle:documents');
            Route::get('/candidates/{candidate}/files/{file}', [CandidateController::class, 'file'])->middleware('throttle:attachments');
            Route::delete('/candidates/{candidate}/files/{file}', [CandidateController::class, 'destroyFile'])->middleware('throttle:presence');
            Route::post('/applications', [JobApplicationController::class, 'store'])->middleware('throttle:messages');
            Route::post('/applications/bulk', [JobApplicationController::class, 'bulk'])->middleware('throttle:presence');
            Route::get('/applications/{application}', [JobApplicationController::class, 'show']);
            Route::post('/applications/{application}/move', [JobApplicationController::class, 'move'])->middleware('throttle:messages');
            Route::post('/applications/{application}/end', [JobApplicationController::class, 'end'])->middleware('throttle:messages');
            Route::post('/applications/{application}/restore', [JobApplicationController::class, 'restore'])->middleware('throttle:presence');
            Route::post('/applications/{application}/note', [JobApplicationController::class, 'note'])->middleware('throttle:messages');
            Route::post('/applications/{application}/offer', [JobApplicationController::class, 'offer'])->middleware('throttle:presence');
            Route::post('/applications/{application}/offer/answer', [JobApplicationController::class, 'answer'])->middleware('throttle:presence');
            Route::post('/applications/{application}/offer/send', [JobApplicationController::class, 'sendOffer'])->middleware('throttle:presence');
            Route::post('/applications/{application}/hire', [JobApplicationController::class, 'hire'])->middleware('throttle:presence');
            Route::post('/applications/{application}/screen', [JobApplicationController::class, 'screen'])->middleware('throttle:assistant');
            Route::post('/applications/{application}/interviews', [InterviewController::class, 'store'])->middleware('throttle:presence');
            Route::get('/interviews', [InterviewController::class, 'index']);
            Route::get('/interviews/{interview}', [InterviewController::class, 'show']);
            Route::put('/interviews/{interview}', [InterviewController::class, 'update'])->middleware('throttle:presence');
            Route::post('/interviews/{interview}/cancel', [InterviewController::class, 'cancel'])->middleware('throttle:presence');
            Route::post('/interviews/{interview}/feedback', [InterviewController::class, 'feedback'])->middleware('throttle:presence');
            Route::get('/interviews/{interview}/ics', [InterviewController::class, 'ics'])->middleware('throttle:attachments');
        });

        Route::get('/feed', [FeedController::class, 'index'])->middleware('throttle:feed');
        Route::get('/feed/changes', [FeedController::class, 'changes'])->middleware('throttle:feed');
        Route::post('/feed/seen', [FeedController::class, 'seen'])->middleware('throttle:feed-actions');
        Route::get('/feed/settings', [FeedSettingsController::class, 'show']);
        Route::put('/feed/settings', [FeedSettingsController::class, 'update'])->middleware('throttle:presence');
        Route::post('/feed/assist', [FeedController::class, 'assist'])->middleware('throttle:assistant');
        Route::post('/feed/posts', [FeedController::class, 'store'])->middleware('throttle:feed-actions');
        Route::get('/feed/scheduled', [FeedScheduleController::class, 'index'])->middleware('throttle:feed');
        Route::patch('/feed/scheduled/{post}', [FeedScheduleController::class, 'update'])->middleware('throttle:feed-actions');
        Route::post('/feed/scheduled/{post}/publish', [FeedScheduleController::class, 'publish'])->middleware('throttle:feed-actions');
        Route::delete('/feed/scheduled/{post}', [FeedScheduleController::class, 'destroy'])->middleware('throttle:feed-actions');
        Route::get('/feed/posts/{post}', [FeedController::class, 'show'])->middleware('throttle:feed');
        Route::patch('/feed/posts/{post}', [FeedController::class, 'update'])->middleware('throttle:feed-actions');
        Route::delete('/feed/posts/{post}', [FeedController::class, 'destroy'])->middleware('throttle:feed-actions');
        Route::put('/feed/posts/{post}/pin', [FeedController::class, 'pin'])->middleware('throttle:feed-actions');
        Route::delete('/feed/posts/{post}/pin', [FeedController::class, 'unpin'])->middleware('throttle:feed-actions');
        Route::put('/feed/posts/{post}/reactions', [FeedController::class, 'react'])->middleware('throttle:feed-actions');
        Route::get('/feed/posts/{post}/comments', [FeedCommentController::class, 'index'])->middleware('throttle:feed');
        Route::post('/feed/posts/{post}/comments', [FeedCommentController::class, 'store'])->middleware('throttle:feed-actions');
        Route::delete('/feed/comments/{comment}', [FeedCommentController::class, 'destroy'])->middleware('throttle:feed-actions');
        Route::post('/feed/files', [FeedFileController::class, 'store'])->middleware('throttle:feed-uploads');
        Route::post('/feed/files/uploads', [FeedFileController::class, 'issue'])->middleware('throttle:feed-uploads');
        Route::post('/feed/files/uploads/{upload}', [FeedFileController::class, 'confirm'])->middleware('throttle:feed-uploads');
        Route::delete('/feed/files/uploads/{upload}', [FeedFileController::class, 'cancel'])->middleware('throttle:feed-actions');
        Route::post('/feed/files/{file}/thumb', [FeedFileController::class, 'thumb'])->middleware('throttle:feed-uploads');
        // No limiter, like profile photos: a page asks for a dozen pictures at once, each count is a write to
        // the cache, and with the cache in the database those writes turned one of them away now and then.
        Route::get('/feed/files/{file}', [FeedFileController::class, 'show']);
        Route::get('/feed/files/{file}/link', [FeedFileController::class, 'link'])->middleware('throttle:feed-files');
        Route::delete('/feed/files/{file}', [FeedFileController::class, 'destroy'])->middleware('throttle:feed-actions');

        Route::post('/billing/archive', [BillingController::class, 'archive']);
        Route::post('/billing/standard', [BillingController::class, 'standard']);
    });
});
