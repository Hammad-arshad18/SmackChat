# Tests (`tests/`)

PHPUnit on in-memory SQLite. Feature tests use `RefreshDatabase`.

```bash
php artisan test --filter=test_name_or_class
```

## Where a test goes

- `Feature/OfficeChatTest.php`: chat, attachments, attendance, schedule, people, plans.
- `Feature/ChannelPostingTest.php`: who can send in a private channel, and what the others can still do.
- `Feature/PollsTest.php`: voting, who may see the count and the names, closing, and options people add.
- `Feature/MessageHistoryTest.php`: paging a conversation, catching up on it, and where reading stopped.
- `Feature/ReadReceiptsTest.php`: who has seen a message, and what does not count as seeing.
- `Feature/AttendanceLedgerTest.php`: one person's month, ledger pages and filters, totals, SmackChat's export, and the time card.
- `Feature/CallsTest.php`: huddles and signaling. Its `setUp` turns `smackchat.channel_calls` on, which customers have off.
- `Feature/OfficePresenceTest.php`: the office place rule on punches, sign-in, and who may change it.
- `Feature/MachineAttendanceTest.php`: offices, connector tokens, machine punches, the days they become, and the machine export.
- `Feature/BiotimeCommandsTest.php`: blocking, bringing back, adding and moving people on the attendance machines, and what the owner is mailed.
- `Feature/LeaveTest.php`: leave types, quotas, approvers, privacy, and what leave does to attendance and the export.
- `Feature/PayrollTest.php`: payslips from salaries, attendance and leave, the way from draft to paid, loans, expenses, settlements and files. `Tests\Support\PayrollOffice` sets a company up.
- `Feature/PayrollAccessTest.php`: who may do what in payroll, and that no amount reaches a log, a push, an event or a readable column.
- `Feature/AssetsTest.php`: handovers, gate passes from going out to coming back, what each of the asset permissions opens, prices, turning it off, and late reminders.
- `Feature/ApprovalsTest.php`: every kind of request in one list, who sees which, and what people are told live and in the bell.
- `Feature/SuppliesTest.php`: supplies requests from asking to receiving, who approves, numbering, the signature, and what each permission opens.
- `Feature/HrTest.php`: the switches of HR management, what each permission opens, the gratuity estimate against a real settlement, reminders, letters, and leaving.
- `Feature/RecruitmentTest.php`: an opening from the first candidate to the day they work here, hiring and taking it back, what an interviewer and each permission sees, that nobody finds their own candidacy, offer amounts, the offer email with its letter and the link the candidate answers with, emails with the calendar file, what the AI is sent of a CV and of what a recruiter writes, deleting candidates after a time, and that no push, event or log says who or what.
- `Feature/FeedTest.php`: the feed on and off, what a post needs, files through this server and straight to a bucket, comments, reactions, who is told, what open pages are told changed, and what leaves with an account.
- `Feature/PermissionsTest.php`: extra access given to one member, and what it must not open.
- `Feature/MemberAccessTest.php`: revoking and restoring someone's access, and resetting their password, without removing them.
- `Feature/EmployeeRecordsTest.php`: employee details, photos, and documents, and who may touch them.
- `Feature/AttachmentStorageTest.php`: chat files and profile photos in a company's bucket (a fake disk), who may touch them, what is refused, and the copies a forward makes.
- `Feature/CompanyStorageTest.php`: connecting a bucket, that every kind of file goes to it, moving older files, and backups.
- `Feature/FileEncryptionTest.php`: that every kind of file is stored encrypted and opens as it was, an app that encrypts what it sends straight to the bucket, what is refused there, and encrypting the files from before. A test that puts bytes into a fake disk by hand, or reads them there, calls `storeFilesAsTheyAre()` first.
- `Feature/RealtimeEventsTest.php`: what is announced through Ably, and that it carries nothing.
- `Feature/AssistantTest.php`: the assistant's settings, what each person's assistant may see, that no tool changes anything, and suggestions. Use `Tests\Support\ScriptedModel` for the model.
- `Feature/AssistantModulesTest.php`: the assistant's tools for pay, assets, supplies and HR letters: only while the part is on, only one's own, and nothing changed. Uses `PayrollOffice`.
- `Feature/AssistantProvidersTest.php`: what is sent to each AI provider and read from its stream.
- `Feature/SecurityTest.php`: proxy spoofing, login lockout, password reset, Ably capability, audit, export, deletion, backup, health.
- `Unit/AppFrameTest.php`: that the styles keep the app to one screen.
- `Unit/`: pure classes (`AttendanceCalculator`, `PayrollCalculator`, `PayPeriods`, `Money`, `AmountInWords`, `LeaveLedger`, `E2eSealer`, `OpaqueId`, `OfficeNetwork`, `XlsxFile`, `FileCipher`).

Add to the file that already covers the area. Name tests as a sentence: `test_only_sender_or_admin_can_delete_a_message`.

## Chat posts

The API only accepts sealed messages, so a test cannot post text directly. Use `Tests\Support\E2eParty`:

- `E2eParty::register($this)` registers a device for the acting user.
- `->send($this, $workspace, $channel, $text, $extra)` seals and posts.
- `->plain($this, $workspace, $channel, $message)` opens a returned message.
- `->shareMissing(...)` hands the channel key to devices that lack it.
- `installVault`, `unlockVault`, `backupChannel`, `claimFromVault` cover the key backup flow.

A second person needs their own `E2eParty` and the key shared to them before they can read.

## What to assert

- User plaintext is absent from the response JSON and from the `messages` table.
- Thread, focus, and notification links use `OpaqueId::encode($id)`, never a raw id.
- A person outside a private channel or DM gets 403, including on attachments and calls.
- Role limits: a member is refused where owner or admin is required.

## Base class behavior

`Tests\TestCase` turns off Vite and runs deferred work inline, so push and mail effects are visible to assertions straight after the request. Mail uses the `array` mailer and the cache is `array`, so rate limiters reset between tests.
