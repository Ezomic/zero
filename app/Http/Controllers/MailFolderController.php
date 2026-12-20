<?php

namespace App\Http\Controllers;

use App\Actions\Mail\CreateMailFolder;
use App\Concerns\InteractsWithCurrentUser;
use App\Models\MailAccount;
use App\Models\MailFolder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MailFolderController extends Controller
{
    use InteractsWithCurrentUser;

    public function store(Request $request, MailAccount $account, CreateMailFolder $create): RedirectResponse
    {
        abort_unless($account->user_id === $this->currentUser()->id, 404);

        $request->validate(['name' => ['required', 'string', 'max:'.CreateMailFolder::MAX_NAME]]);

        try {
            $folder = $create->handle($account, $request->string('name')->toString());
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('Creating a mail folder failed.', ['account' => $account->id, 'exception' => $e->getMessage()]);

            return back()->withInput()->with('error', 'The mail server would not create that folder.');
        }

        return redirect()
            ->route('inbox.index', ['account' => $account->id, 'folder' => $folder->local_name])
            ->with('status', 'Folder '.MailFolder::displayName($folder->local_name).' is ready.');
    }
}
