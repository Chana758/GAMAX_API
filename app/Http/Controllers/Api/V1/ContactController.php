<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Notifications\ContactReceived;
use App\Notifications\StaffAlert;
use App\Services\OrderNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

/** POST /contact — the Contact page form: saved, emailed to the shop, and sent to staff on Telegram. */
class ContactController extends Controller
{
    public function store(Request $request, OrderNotifier $notifier): JsonResponse
    {
        // Robots fill every field; people never see this one
        if (filled($request->input('website'))) {
            return response()->json(['success' => true, 'message' => 'Message sent.'], 201);
        }

        $data = $request->validate([
            'name'    => ['required', 'string', 'max:100'],
            'email'   => ['required', 'email', 'max:255'],
            'phone'   => ['nullable', 'string', 'max:20', 'regex:/^[+\d\s\-()]{6,20}$/'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'message.min' => 'Please tell us a little more (at least 10 characters).',
            'phone.regex' => 'Enter a phone number with digits only.',
        ]);

        $message = ContactMessage::create($data + [
            'user_id' => $request->user('sanctum')?->id,
            'ip'      => $request->ip(),
        ]);

        $to = config('shop.contact.email');
        if ($to) {
            Notification::route('mail', $to)->notify(new ContactReceived($message));
        }
        $notifier->staff(StaffAlert::CONTACT, contact: $message);

        return response()->json(['success' => true, 'message' => 'Message sent.'], 201);
    }
}
