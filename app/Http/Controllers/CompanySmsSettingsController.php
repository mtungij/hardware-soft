<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanySmsSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CompanySmsSettingsController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->company_id && $user->can('sms.settings.manage'), 403);
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'sms_api_token' => ['nullable', 'string', 'max:4096', 'regex:/\A[\x21-\x7E]+\z/D'],
            'default_language' => ['required', 'in:en,sw'],
            'message_signature' => ['nullable', 'string', 'max:120'],
        ]);

        DB::transaction(function () use ($user, $input) {
            Company::withoutGlobalScopes()->lockForUpdate()->findOrFail($user->company_id);
            $setting = CompanySmsSetting::withoutGlobalScopes()->firstOrNew(['company_id' => $user->company_id]);
            $setting->fill([
                'enabled' => $input['enabled'], 'provider' => 'kadolab',
                'default_language' => $input['default_language'], 'message_signature' => $input['message_signature'] ?? null,
            ]);
            if (filled($input['sms_api_token'] ?? null)) {
                $setting->api_token = $input['sms_api_token'];
            }
            $setting->save();
        });

        return redirect()->route('settings.sms')->with('sms_feedback', __('sms.settings_saved'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->company_id && $user->can('sms.settings.manage'), 403);
        $request->validate(['confirm_removal' => ['accepted']]);

        DB::transaction(function () use ($user) {
            Company::withoutGlobalScopes()->lockForUpdate()->findOrFail($user->company_id);
            CompanySmsSetting::withoutGlobalScopes()->where('company_id', $user->company_id)->update(['api_token' => null, 'enabled' => false]);
        });

        return redirect()->route('settings.sms')->with('sms_feedback', __('sms.token_removed'));
    }
}
