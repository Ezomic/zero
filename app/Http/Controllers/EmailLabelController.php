<?php

namespace App\Http\Controllers;

use App\Models\Email;
use App\Support\MailLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The user's own say on a label, which Claude never overwrites. What Claude
 * said stays in ai_label, so its mistakes can be counted.
 */
class EmailLabelController extends Controller
{
    public function update(Request $request, Email $email): RedirectResponse
    {
        abort_unless($email->mailAccount?->user_id === auth()->id(), 403);

        $request->validate(['label' => ['nullable', Rule::enum(MailLabel::class)]]);

        $label = MailLabel::tryFrom($request->string('label')->toString());

        // Every copy of the message, which share one ULID across folders.
        Email::where('mail_account_id', $email->mail_account_id)
            ->where('ulid', $email->ulid)
            ->update(['label' => $label?->value, 'label_source' => MailLabel::SOURCE_USER, 'labelled_at' => now()]);

        return back()->with('status', $label ? 'Labelled '.$label->title().'.' : 'Label removed.');
    }
}
