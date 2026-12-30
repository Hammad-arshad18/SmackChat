@php($contact = config('app.support_email') ?: config('mail.from.address'))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Privacy Policy · {{ config('app.name', 'SmackChat') }}</title>
    <meta name="description" content="How SmackChat handles your data: what we collect, why, who we share it with, and how to delete it.">
    <link rel="canonical" href="{{ rtrim(config('app.url'), '/') }}/privacy">
    <style>
        :root { color-scheme: light dark; --bg: #FAF9F6; --text: #1B1A17; --muted: #6B6860; --line: #E4E1DA; --accent: #2F6B4F; }
        @media (prefers-color-scheme: dark) { :root { --bg: #111214; --text: #ECEAE4; --muted: #A09D95; --line: #2A2B2F; --accent: #7BC6A0; } }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 16px/1.65 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 720px; margin: 0 auto; padding: 48px 20px 80px; }
        h1 { font-size: 34px; line-height: 1.2; margin: 0 0 6px; letter-spacing: -0.02em; }
        h2 { font-size: 20px; margin: 40px 0 8px; padding-top: 20px; border-top: 1px solid var(--line); }
        p, li { color: var(--text); }
        ul { padding-left: 22px; }
        li { margin: 6px 0; }
        .muted { color: var(--muted); }
        a { color: var(--accent); }
        table { width: 100%; border-collapse: collapse; font-size: 15px; margin: 12px 0; }
        th, td { text-align: left; vertical-align: top; padding: 10px 8px; border-bottom: 1px solid var(--line); }
        th { font-weight: 600; }
        @media (max-width: 560px) { table, tbody, tr, td, th { display: block; } thead { display: none; } td { border: 0; padding: 2px 0; } tr { padding: 10px 0; border-bottom: 1px solid var(--line); } td:first-child { font-weight: 600; } }
    </style>
</head>
<body>
<main>
    <p class="muted"><a href="{{ url('/') }}">{{ config('app.name', 'SmackChat') }}</a></p>
    <h1>Privacy Policy</h1>
    <p class="muted">Last updated 30 December 2026</p>

    <p>SmackChat is a workplace messaging, calling and attendance service, available on the web and as apps for Android and iOS. This policy explains what data the service handles, why, who it is shared with, and the choices you have. It applies to the website at {{ preg_replace('#^https?://#', '', rtrim(config('app.url'), '/')) }} and to the SmackChat mobile apps.</p>

    <p>SmackChat is used by organisations (“workspaces”). People join a workspace only when an owner or admin invites them. Your workspace’s owners and admins decide how the workspace is used. For data inside a workspace, such as attendance records, your organisation is generally the party responsible for that data, and we process it for them.</p>

    <h2>Data we collect and why</h2>
    <table>
        <thead><tr><th>Data</th><th>Why we use it</th></tr></thead>
        <tbody>
        <tr><td>Name, email address, password (stored only as a secure hash), profile photo, status</td><td>To create and secure your account, show you to your teammates, and send account emails such as invitations and password resets.</td></tr>
        <tr><td>Messages you write</td><td>To deliver them. Messages you write are end-to-end encrypted on your device. The server stores only ciphertext and cannot read them. Some automatic posts made by the service itself (for example welcome notes and attendance summaries) are not encrypted so they can be shown in timesheets.</td></tr>
        <tr><td>Votes in polls</td><td>To count them. The question and the options are end-to-end encrypted, and we store which option you chose. Your teammates can see your choice unless the poll is marked anonymous.</td></tr>
        <tr><td>Files and photos you attach</td><td>To store and deliver them to the members of the conversation. Attachments are not end-to-end encrypted: they are kept in private storage, in your workspace's own Cloudflare storage or, while it has none, on our server or with our storage provider (Cloudflare), so they can be served.</td></tr>
        <tr><td>What you post on the feed, when your workspace uses it: posts, pictures, documents, comments and reactions</td><td>To show them to the members of your workspace. The feed is not end-to-end encrypted: what you write is encrypted where it is stored, and the server can read them. Files are kept like attachments. Posts stay until you or a moderator delete them, and they are deleted with your account. If your workspace uses the assistant and you ask it to help write a post, the text you are writing is sent to your workspace's AI provider, without the names of your colleagues.</td></tr>
        <tr><td>Encryption keys</td><td>Your device creates its own keys. A backup of your keys is stored on the server, locked with a key derived from your password on your device, so you can read your messages on a new device. We cannot open it.</td></tr>
        <tr><td>Attendance records: clock-in and clock-out times, breaks, and the precise location and IP address at the moment you clock in or out</td><td>To record working time and let your workspace check that people clock in from the office, when the workspace turns those checks on. When those checks are on, your location is also checked when you start or end a break and, if your workspace asks for it, when you sign in; those checks are not stored. Location is read only when you tap one of these, never in the background.</td></tr>
        <tr><td>Attendance machine records, when your workspace connects one: your employee code, name and department in that system, the time of each punch, and which machine it was. Fingerprints, face data and photos are never sent to us.</td><td>To record working time for workspaces that use an attendance machine.</td></tr>
        <tr><td>Employee details, when your workspace keeps them: employment details, date of birth, nationality, contact and emergency contact details, ID, passport and visa numbers, and documents such as contracts</td><td>To let your workspace keep its staff records. Your workspace enters these. Only its owners, admins, and the people they choose can see them; you can see your own details. ID, passport and visa numbers and home addresses are stored encrypted. Documents are stored in your workspace's own Cloudflare storage or, while it has none, on our server, and are not end-to-end encrypted.</td></tr>
        <tr><td>Payroll details, when your workspace uses payroll: salary, allowances and deductions, bank account details, payslips, advances and loans, and expenses with their receipts</td><td>To let your workspace work out and record your pay. Only the workspace owner and the people they choose can see them; you can see your own payslips and requests. Amounts and bank details are stored encrypted. Receipts are stored in your workspace's own Cloudflare storage or, while it has none, on our server. We do not make payments. Your workspace keeps finished payslips, with your name, after you leave or delete your account; the other payroll details are deleted with your account.</td></tr>
        <tr><td>Calls: microphone and camera</td><td>To carry voice and video calls you start or answer. Call audio and video travel directly between participants (or through a relay server when a direct connection is not possible) and are not recorded or stored.</td></tr>
        <tr><td>AI assistant (Tock), when your workspace turns it on: the questions you ask it, its answers, and what is looked up for them</td><td>To answer you. Your question and the workspace information needed for it (which can include names, job titles, working hours, leave, leave allowances and channel names that you are allowed to see and, when you ask about them, your own payslips with their amounts, your advances, loans and expense claims, the company items you have, your supplies requests, your requests for HR letters, your unread notifications other than those of the feed, and how many requests wait for your decision) are sent to the AI provider your workspace chose. It is not given your messages, files, ID numbers, home address, location, bank details, anyone else's pay, the text of a letter, or the reason for a leave request or a loan, unless you type them in yourself. Your conversations with it are stored encrypted, only you can open them, and they are deleted 90 days after the last message, or earlier when you delete them. It changes nothing until you confirm.</td></tr>
        <tr><td>Recruitment, when your workspace uses it: if you applied for a job there, your name, contact details, CV, the interviews you had, what the interviewers thought, and what you were offered</td><td>So that the workspace can consider you for the job. Staff of that workspace enter these details; you do not need a SmackChat account. Your CV is a file the server can read and is not end-to-end encrypted. Interviewers see your name and your CV only. If you are emailed an offer, the link in it lets you accept or decline without an account: it is yours alone, works once, and we keep only a fingerprint of it; an offer letter attached to that email is kept with the offer, for the people of that workspace who see what is offered. If a recruiter asks the AI assistant to read your CV, its text is sent to the AI provider that workspace chose, after your name, email addresses, phone numbers, links and location and the lines about your age, gender, nationality and the like were taken out as far as they can be recognised; a street address inside a sentence, or your name spelled differently, can remain. What comes back is an opinion for the recruiter, and a person decides. If you are not hired, your details are deleted after the time that workspace set, a year unless it chose otherwise. If you are hired and join, your CV is added to your employee documents once someone who approves documents there has looked at it, and nothing else of your application is shown to you or copied into your record. Ask that workspace to see, correct or delete what it holds about you.</td></tr>
        <tr><td>Payslip design, when someone who sets up payroll asks the AI for one: a picture of your company's letterhead and what they typed</td><td>To fit payslips to the letterhead. It is sent to the AI provider your workspace chose, without names, salaries or payslips.</td></tr>
        <tr><td>Device and push information: device name, push notification tokens</td><td>To keep you signed in on that device and to deliver message notifications and incoming-call alerts. Notification content never contains the text of encrypted messages.</td></tr>
        <tr><td>Security logs: IP address, browser or device type, sign-in and admin actions</td><td>To protect accounts, stop abuse, and give workspace admins an audit log.</td></tr>
        </tbody>
    </table>
    <p>We do not sell your data, we do not show ads, and we do not use advertising identifiers or third-party analytics or tracking in the apps.</p>

    <h2>Who we share data with</h2>
    <ul>
        <li><strong>Members of your workspace</strong> see your profile and the messages, files and attendance information that the workspace’s settings allow.</li>
        <li><strong>Service providers</strong> who run parts of the service for us, under contract, and only for that purpose: hosting and storage, email delivery, real-time messaging delivery (which carries only encrypted message content and metadata), call relay servers, and push notification services (Google Firebase Cloud Messaging, Apple Push Notification service, Expo, and your browser’s push service).</li>
        <li><strong>The AI provider your workspace chose</strong>, only when your workspace has turned on the AI assistant (Tock), and only for what you ask it, to design payslips on your letterhead, to read the CV of someone who applied for a job when a recruiter asks for that, or to help a recruiter word a job opening or an email to an applicant, without the applicant's name, contacts and what is offered: Anthropic (Claude), OpenAI (ChatGPT) or OpenCode. Your workspace uses its own account with that provider, whose terms apply to how it handles and keeps the data.</li>
        <li><strong>Legal reasons</strong>: when the law requires it, or to protect the rights and safety of our users and the service. End-to-end encrypted messages cannot be disclosed in readable form because we do not hold the keys.</li>
    </ul>

    <h2>Security</h2>
    <p>Data is sent over encrypted connections (HTTPS/TLS). Passwords are hashed. Sign-in tokens on phones are kept in the operating system’s secure storage. Messages you write are end-to-end encrypted as described above.</p>

    <h2>How long we keep data</h2>
    <p>We keep your account data for as long as your account exists. Workspace data, such as messages, files and attendance records, is kept for as long as the workspace keeps it or until it is deleted by its owners. Security logs are kept only as long as needed to protect the service. When an account or workspace is deleted, its data is removed from our active systems, and from backups as they are replaced.</p>

    <h2>Your choices and rights</h2>
    <ul>
        <li><strong>Access and export</strong>: you can download a copy of your data from your account settings, in the app or on the web. For copies of documents your workspace keeps about you, ask your workspace.</li>
        <li><strong>Correction</strong>: you can change your name, photo and status at any time.</li>
        <li><strong>Deletion</strong>: you can delete your account from your account settings, in the app (Settings → Delete account) or on the web. You can also ask us to delete it by emailing us. If you own a workspace, transfer or delete it first.</li>
        <li><strong>Permissions</strong>: you can turn off location, camera, microphone and notification access in your phone’s settings at any time. Features that need them (clocking in with location checks, calls, alerts) will stop working until you turn them back on.</li>
    </ul>
    <p>Depending on where you live, you may have further rights, such as to object to processing or to complain to a data protection authority. Contact us to use them.</p>

    <h2>Children</h2>
    <p>SmackChat is a workplace tool and is not directed at children under 13. We do not knowingly collect data from children under 13. If you believe a child under 13 has an account, contact us and we will delete it.</p>

    <h2>Changes</h2>
    <p>If we change this policy, we will update the date at the top of this page, and tell you in the app when the change is significant.</p>

    <h2>Contact</h2>
    <p>Questions or requests about privacy:
        @if ($contact)
            <a href="mailto:{{ $contact }}">{{ $contact }}</a>
        @else
            use the contact details on our Google Play or App Store listing.
        @endif
    </p>
</main>
</body>
</html>
