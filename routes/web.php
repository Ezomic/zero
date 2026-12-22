<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\Auth\GoogleOAuthController;
use App\Http\Controllers\Auth\MicrosoftOAuthController;
use App\Http\Controllers\CalendarEventController;
use App\Http\Controllers\ComposeController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DraftController;
use App\Http\Controllers\EmailAttachmentController;
use App\Http\Controllers\EmailLabelController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\MailAccountController;
use App\Http\Controllers\MailFolderController;
use App\Http\Controllers\MailRuleController;
use App\Http\Controllers\OutgoingMessageController;
use App\Http\Controllers\SavedSearchController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SenderController;
use App\Http\Controllers\SnoozeController;
use App\Http\Controllers\TriageController;
use App\Http\Controllers\UnsubscribeController;
use App\Services\Mail\GraphMailSyncService;
use App\Services\Mail\ImapSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Assumes Laravel Breeze (or similar) already provides /login, /register, etc.
// and the 'auth' middleware group below.

// Root is public: logged-out visitors get the marketing landing, signed-in
// users get their inbox at the same URL (so no inbox URL changes). The inbox
// branch is only reachable when authenticated, so no mail data leaks to guests.
Route::get('/', function (Request $request, ImapSyncService $imap, GraphMailSyncService $graph) {
    if (! auth()->check()) {
        return view('landing');
    }

    return app(InboxController::class)->index($request, $imap, $graph);
})->name('inbox.index');

// Public, and linked from the landing page: the OAuth consent screens of
// Google and Microsoft link to them.
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/terms', 'terms')->name('terms');

Route::middleware(['auth'])->group(function () {

    Route::get('/triage', [TriageController::class, 'index'])->name('triage.index');
    Route::post('/triage/{email}/delete', [TriageController::class, 'delete'])->name('triage.delete');
    Route::post('/triage/{email}/move', [TriageController::class, 'move'])->name('triage.move');
    Route::post('/triage/{email}/skip', [TriageController::class, 'skip'])->name('triage.skip');
    Route::post('/triage/reset-skipped', [TriageController::class, 'resetSkipped'])->name('triage.resetSkipped');

    // Must precede /emails/{email} so "ref" isn't bound as an email id.
    Route::get('/emails/ref/{ulid}', [InboxController::class, 'showByRef'])->name('inbox.showByUlid');
    Route::get('/emails/{email}', [InboxController::class, 'show'])->name('inbox.show');
    Route::get('/emails/{email}/panel', [InboxController::class, 'panel'])->name('inbox.panel');
    Route::post('/emails/{email}/archive', [InboxController::class, 'archive'])->name('inbox.archive');
    Route::post('/emails/{email}/unarchive', [InboxController::class, 'unarchive'])->name('inbox.unarchive');
    Route::post('/emails/{email}/star', [InboxController::class, 'toggleStar'])->name('inbox.toggleStar');
    Route::post('/emails/{email}/label', [EmailLabelController::class, 'update'])->name('inbox.label');
    Route::post('/emails/{email}/mute', [InboxController::class, 'toggleMute'])->name('inbox.toggleMute');
    Route::post('/emails/{email}/mark-unread', [InboxController::class, 'markUnread'])->name('inbox.markUnread');
    Route::post('/emails/{email}/move', [InboxController::class, 'move'])->name('inbox.move');
    Route::delete('/emails/{email}', [InboxController::class, 'destroy'])->name('inbox.destroy');
    Route::post('/emails/bulk', [InboxController::class, 'bulk'])->name('inbox.bulk');
    Route::get('/api/unread-count', [InboxController::class, 'unreadCount'])->name('inbox.unreadCount');
    Route::get('/api/new-emails', [InboxController::class, 'newEmails'])->name('inbox.newEmails');

    Route::post('/emails/{email}/unsubscribe', [UnsubscribeController::class, 'store'])->name('inbox.unsubscribe');

    Route::get('/saved-searches', [SavedSearchController::class, 'index'])->name('savedSearches.index');
    Route::post('/saved-searches', [SavedSearchController::class, 'store'])->name('savedSearches.store');
    Route::patch('/saved-searches/{savedSearch}', [SavedSearchController::class, 'update'])->name('savedSearches.update');
    Route::post('/saved-searches/{savedSearch}/move', [SavedSearchController::class, 'move'])->name('savedSearches.move');
    Route::delete('/saved-searches/{savedSearch}', [SavedSearchController::class, 'destroy'])->name('savedSearches.destroy');

    Route::redirect('/archive-rules', '/mail-rules');
    Route::get('/mail-rules', [MailRuleController::class, 'index'])->name('mailRules.index');
    Route::post('/mail-rules', [MailRuleController::class, 'store'])->name('mailRules.store');
    Route::post('/mail-rules/{rule}/move', [MailRuleController::class, 'move'])->name('mailRules.move');
    Route::delete('/mail-rules/{rule}', [MailRuleController::class, 'destroy'])->name('mailRules.destroy');
    Route::get('/mail-rules/{rule}/apply', [MailRuleController::class, 'preview'])->name('mailRules.preview');
    Route::post('/mail-rules/{rule}/apply', [MailRuleController::class, 'apply'])->name('mailRules.apply');
    Route::post('/mail-rules/undo/{email}', [MailRuleController::class, 'undo'])->name('mailRules.undo');

    Route::get('/sender', [SenderController::class, 'show'])->name('sender.show');
    Route::post('/sender/bulk', [SenderController::class, 'bulk'])->name('sender.bulk');

    Route::get('/snoozed', [SnoozeController::class, 'index'])->name('snoozed.index');
    Route::post('/emails/{email}/snooze', [SnoozeController::class, 'store'])->name('inbox.snooze');
    Route::delete('/emails/{email}/snooze', [SnoozeController::class, 'destroy'])->name('inbox.unsnooze');

    Route::get('/attachments', [EmailAttachmentController::class, 'index'])->name('attachments.index');
    Route::get('/attachments/{attachment}', [EmailAttachmentController::class, 'show'])->name('attachments.download');

    Route::post('/emails/{email}/calendar-event', [CalendarEventController::class, 'store'])->name('inbox.calendarEvent');

    Route::get('/emails/{email}/reply', [ComposeController::class, 'reply'])->name('compose.reply');
    Route::get('/emails/{email}/reply-all', [ComposeController::class, 'replyAll'])->name('compose.replyAll');
    Route::get('/emails/{email}/forward', [ComposeController::class, 'forward'])->name('compose.forward');

    Route::get('/compose', [ComposeController::class, 'create'])->name('compose.create');
    Route::post('/compose', [ComposeController::class, 'store'])->name('compose.store');

    Route::get('/outgoing', [OutgoingMessageController::class, 'index'])->name('outgoing.index');
    Route::post('/outgoing/{outgoing}/undo', [OutgoingMessageController::class, 'undo'])->whereNumber('outgoing')->name('outgoing.undo');
    Route::delete('/outgoing/{outgoing}', [OutgoingMessageController::class, 'dismiss'])->whereNumber('outgoing')->name('outgoing.dismiss');

    Route::get('/drafts', [DraftController::class, 'index'])->name('drafts.index');
    Route::post('/drafts', [DraftController::class, 'autosave'])->name('drafts.autosave');
    Route::delete('/drafts/{draft}', [DraftController::class, 'destroy'])->name('drafts.destroy');

    Route::get('/contacts/search', [ContactController::class, 'search'])->name('contacts.search');

    Route::get('/accounts', [MailAccountController::class, 'index'])->name('accounts.index');
    Route::get('/accounts/create', [MailAccountController::class, 'create'])->name('accounts.create');
    Route::post('/accounts', [MailAccountController::class, 'store'])->name('accounts.store');
    Route::get('/accounts/{account}/edit', [MailAccountController::class, 'edit'])->name('accounts.edit');
    Route::put('/accounts/{account}', [MailAccountController::class, 'update'])->name('accounts.update');
    Route::delete('/accounts/{account}', [MailAccountController::class, 'destroy'])->name('accounts.destroy');
    Route::post('/accounts/sync', [MailAccountController::class, 'syncAll'])->name('accounts.syncAll');
    Route::post('/accounts/{account}/sync', [MailAccountController::class, 'sync'])->name('accounts.sync');
    Route::post('/accounts/{account}/folders', [MailFolderController::class, 'store'])->name('folders.store');
    Route::post('/accounts/{account}/reenable', [MailAccountController::class, 'reenable'])->name('accounts.reenable');

    Route::get('/auth/google/redirect', [GoogleOAuthController::class, 'redirect'])->name('auth.google.redirect');
    Route::get('/auth/google/callback', [GoogleOAuthController::class, 'callback'])->name('auth.google.callback');

    Route::get('/auth/microsoft/redirect', [MicrosoftOAuthController::class, 'redirect'])->name('auth.microsoft.redirect');
    Route::get('/auth/microsoft/callback', [MicrosoftOAuthController::class, 'callback'])->name('auth.microsoft.callback');

    Route::get('/security', [SecurityController::class, 'show'])->name('security.show');

    Route::get('/assistant', [AssistantController::class, 'index'])->name('assistant.index');
    Route::post('/assistant', [AssistantController::class, 'store'])->middleware('throttle:assistant')->name('assistant.store');
    Route::get('/assistant/{conversation}', [AssistantController::class, 'show'])->whereNumber('conversation')->name('assistant.show');
    Route::post('/assistant/{conversation}/messages', [AssistantController::class, 'message'])->whereNumber('conversation')->middleware('throttle:assistant')->name('assistant.message');
    Route::post('/assistant/{conversation}/retry', [AssistantController::class, 'retry'])->whereNumber('conversation')->name('assistant.retry');
    Route::post('/assistant/actions/{action}/approve', [AssistantController::class, 'approve'])->whereNumber('action')->name('assistant.approve');
    Route::post('/assistant/actions/{action}/decline', [AssistantController::class, 'decline'])->whereNumber('action')->name('assistant.decline');
});

require __DIR__.'/auth.php';
