<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The text of a kind of letter. What stands in {curly brackets} is a detail of the person, and what stands
 * in [square brackets] is asked of whoever writes the letter. People never see either: they see fields.
 */
class LetterTemplate extends Model
{
    /** To start from. A company changes them, or deletes them. */
    public const STARTERS = [
        [
            'name' => 'Employment certificate', 'on_request' => true, 'countersign' => false,
            'facts' => ['name', 'job_title', 'department', 'employee_number', 'start_date'],
            'prompt' => 'Write an employment certificate for {name}, addressed to {addressed_to}. Confirm that they work for us now, in which position and since when. Keep it formal and short.',
            'body' => "To {addressed_to},\n\nThis is to certify that {name} is employed by {company} as {job_title}, and has worked for us since {start_date}. The employment is current as of the date of this letter.\n\nWe issue this certificate at the request of the employee, without any liability on the part of the company. Please contact us if you wish to confirm what it says.",
        ],
        [
            'name' => 'Salary certificate', 'on_request' => true, 'countersign' => false,
            'facts' => ['name', 'job_title', 'employee_number', 'start_date', 'basic_pay', 'total_pay'],
            'prompt' => 'Write a salary certificate for {name}, addressed to {addressed_to}. Confirm the position, since when they work for us, the basic pay and the pay with fixed allowances. Keep it formal and short.',
            'body' => "To {addressed_to},\n\nThis is to certify that {name} is employed by {company} as {job_title}, and has worked for us since {start_date}.\n\nThe basic pay is {basic_pay}. Together with the fixed allowances it comes to {total_pay}.\n\nWe issue this certificate at the request of the employee, without any liability on the part of the company.",
        ],
        [
            'name' => 'No objection certificate', 'on_request' => true, 'countersign' => false,
            'facts' => ['name', 'nationality', 'passport_number', 'job_title', 'start_date'],
            'prompt' => 'Write a no objection certificate for {name}, addressed to {addressed_to}. Say that they work for us, and that the company does not object to what they ask for. Keep it formal.',
            'body' => "To {addressed_to},\n\nThis is to confirm that {name} is employed by {company} as {job_title}, and has worked for us since {start_date}.\n\nThe company has no objection to [What the company does not object to].\n\nWe issue this letter at the request of the employee. It does not commit the company to any payment or guarantee.",
        ],
        [
            'name' => 'Experience certificate', 'on_request' => true, 'countersign' => false,
            'facts' => ['name', 'job_title', 'department', 'start_date', 'last_day'],
            'prompt' => 'Write an experience certificate for {name}, who worked for us and leaves or has left. Give the position and the dates, thank them for their work and wish them well.',
            'body' => "To {addressed_to},\n\nThis is to certify that {name} worked for {company} as {job_title} from {start_date} to {last_day}.\n\nDuring this time we found them reliable and professional in their work. We thank them for what they contributed, and wish them every success in the future.",
        ],
        [
            'name' => 'Resignation accepted', 'on_request' => false, 'countersign' => false,
            'facts' => ['start_date', 'last_day'],
            'prompt' => 'Accept the resignation of {name}. Confirm the last working day, thank them for their work, and say what has to be handed over and returned before then. Friendly and clear.',
            'body' => "Dear {name},\n\nWe confirm that we have received your resignation from your position as {job_title}, and that we accept it. Your last working day at {company} will be {last_day}.\n\nBefore then, please hand over your work to your manager and return everything that belongs to the company, such as your laptop, phone, access card and keys. Your final settlement will be prepared once this is done.\n\nThank you for your work with us. We wish you every success in what comes next.",
        ],
        [
            'name' => 'Contract renewal', 'on_request' => false, 'countersign' => true,
            'facts' => [],
            'prompt' => 'Offer {name} the renewal of their contract. Say when the contract now ends, from when to when the new one runs, and that the other terms stay the same. Ask them to sign if they agree.',
            'body' => "Dear {name},\n\nYour present contract with {company} as {job_title} ends on {contract_end}. We are pleased with your work and would like to continue it.\n\nWe offer to renew your contract from [Date the new contract starts] to [Date the new contract ends]. All other terms and conditions of your employment remain unchanged.\n\nIf you agree, please sign below and return a copy to HR.",
        ],
        [
            'name' => 'Warning letter', 'on_request' => false, 'countersign' => true,
            'facts' => [],
            'prompt' => 'Write a formal warning to {name}. Say what happened and when, why it is not acceptable, what we expect from now on, and what may follow if it happens again. Firm, fair and without insults.',
            'body' => "Dear {name},\n\nThis letter is a formal warning. On [Date it happened], the following took place:\n\n[What happened]\n\nThis is not in line with what the company expects of its employees. From now on we expect the following of you: [What has to change]\n\nIf this happens again, further steps may follow, up to the end of your employment. If you see the matter differently, you may answer in writing.\n\nPlease sign below to confirm that you have received this letter. Your signature does not mean that you agree with it.",
        ],
        [
            'name' => 'End of employment', 'on_request' => false, 'countersign' => true,
            'facts' => ['start_date', 'last_day'],
            'prompt' => 'Tell {name} that their employment ends. Give the last working day and the reason, and say what happens with the final settlement and what has to be returned. Respectful and clear.',
            'body' => "Dear {name},\n\nWe regret to inform you that your employment with {company} as {job_title} will end. Your last working day will be {last_day}.\n\nThe reason for this decision is the following: [Reason]\n\nYour final settlement, with your pay up to the last day and what else you are entitled to, will be prepared after you have returned everything that belongs to the company.\n\nPlease sign below to confirm that you have received this letter.",
        ],
    ];

    protected $fillable = ['workspace_id', 'name', 'body', 'prompt', 'facts', 'countersign', 'on_request'];

    protected function casts(): array
    {
        return ['facts' => 'array', 'countersign' => 'boolean', 'on_request' => 'boolean'];
    }

    /** What the AI is asked when someone starts from this one. */
    public function prompt(): string
    {
        return $this->prompt ?: 'Write the letter “'.$this->name.'” for {name}. Keep what the text says, and make it clear, formal and complete.';
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'body' => $this->body, 'prompt' => $this->prompt(), 'facts' => $this->facts ?? [], 'countersign' => $this->countersign, 'on_request' => $this->on_request];
    }
}
