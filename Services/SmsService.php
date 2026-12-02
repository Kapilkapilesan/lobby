<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\SmsSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsService
{
    private const API_URL    = 'https://app.notify.lk/api/v1/send';
    private const STATUS_URL = 'https://app.notify.lk/api/v1/status';

    public function __construct(
        private SmsSettings $settings,
        private string $hotelName = '',
    ) {}

    /**
     * Build a SmsService for a given branch, loading its settings from the branch DB.
     */
    public static function forBranch(Branch $branch): self
    {
        app(\App\Services\BranchDatabaseManager::class)->configureBranchConnection($branch);
        $settings = SmsSettings::firstOrNew([]);
        return new self($settings, $branch->name);
    }

    public function getSettings(): SmsSettings
    {
        return $this->settings;
    }

    public function isEnabled(): bool
    {
        return (bool) $this->settings->sms_enabled
            && !empty($this->settings->sms_user_id)
            && !empty($this->settings->sms_api_key)
            && !empty($this->settings->sms_sender_id);
    }

    public function send(string $to, string $message): array
    {
        if (!$this->isEnabled()) {
            return ['success' => false, 'message' => 'SMS not configured.'];
        }

        $to = preg_replace('/[\s\-\(\)]+/', '', $to);
        if (str_starts_with($to, '0')) {
            $to = '94' . substr($to, 1);
        }

        try {
            $response = Http::timeout(15)->get(self::API_URL, [
                'user_id'   => $this->settings->sms_user_id,
                'api_key'   => $this->settings->sms_api_key,
                'sender_id' => $this->settings->sms_sender_id,
                'to'        => $to,
                'message'   => mb_substr($message, 0, 621),
            ]);

            $body = $response->json();

            if (($body['status'] ?? '') === 'success') {
                return ['success' => true, 'message' => 'Sent'];
            }

            $err = $body['message'] ?? $body['data'] ?? 'Unknown error';
            Log::warning("SMS failed for {$to}: {$err}");
            return ['success' => false, 'message' => $err];

        } catch (\Throwable $e) {
            Log::error("SMS exception for {$to}: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function sendBookingConfirmation(string $to, string $guestName, string $bookingNumber, string $room, string $checkIn, string $checkOut): array
    {
        if (!$this->settings->sms_on_booking) {
            return ['success' => false, 'message' => 'Booking SMS disabled.'];
        }

        $hotel   = $this->hotelName;
        $default = "Dear {$guestName}, your booking #{$bookingNumber} at {$hotel} is confirmed. Room: {$room}. Check-in: {$checkIn}. Check-out: {$checkOut}. Thank you!";
        $message = $this->applyTemplate($this->settings->sms_msg_booking, $default, [
            '{name}' => $guestName, '{booking}' => $bookingNumber, '{hotel}' => $hotel,
            '{room}' => $room, '{checkin}' => $checkIn, '{checkout}' => $checkOut,
        ]);

        return $this->send($to, $message);
    }

    public function sendCheckIn(string $to, string $guestName, string $bookingNumber, string $room, string $checkOut): array
    {
        if (!$this->settings->sms_on_checkin) {
            return ['success' => false, 'message' => 'Check-in SMS disabled.'];
        }

        $hotel   = $this->hotelName;
        $default = "Welcome, {$guestName}! You have checked in to {$hotel}. Booking: #{$bookingNumber}, Room: {$room}. Expected checkout: {$checkOut}. Enjoy your stay!";
        $message = $this->applyTemplate($this->settings->sms_msg_checkin, $default, [
            '{name}' => $guestName, '{booking}' => $bookingNumber, '{hotel}' => $hotel,
            '{room}' => $room, '{checkout}' => $checkOut,
        ]);

        return $this->send($to, $message);
    }

    public function sendCheckOut(string $to, string $guestName, string $bookingNumber, string $room): array
    {
        if (!$this->settings->sms_on_checkout) {
            return ['success' => false, 'message' => 'Check-out SMS disabled.'];
        }

        $hotel   = $this->hotelName;
        $default = "Dear {$guestName}, you have successfully checked out of {$hotel}. Booking: #{$bookingNumber}, Room: {$room}. Thank you for staying with us!";
        $message = $this->applyTemplate($this->settings->sms_msg_checkout, $default, [
            '{name}' => $guestName, '{booking}' => $bookingNumber, '{hotel}' => $hotel,
            '{room}' => $room,
        ]);

        return $this->send($to, $message);
    }

    public function sendCallThankYou(string $to, string $callerName): array
    {
        if (!$this->settings->sms_on_call) {
            return ['success' => false, 'message' => 'Call SMS disabled.'];
        }

        $hotel   = $this->hotelName;
        $default = "Dear {$callerName}, thank you for calling {$hotel}. We appreciate your interest and will get back to you shortly.";
        $message = $this->applyTemplate($this->settings->sms_msg_call, $default, [
            '{name}' => $callerName, '{hotel}' => $hotel,
        ]);

        return $this->send($to, $message);
    }

    public function sendMaintenanceAssignment(string $to, string $staffName, string $title, string $priority, string $location, string $hotel): array
    {
        if (!($this->settings->sms_on_maintenance ?? true)) {
            return ['success' => false, 'message' => 'Maintenance SMS disabled.'];
        }

        $default = "Hi {$staffName}, you have been assigned a maintenance task at {$hotel}. Task: {$title}. Priority: {$priority}. Location: {$location}. Please attend to it promptly.";

        return $this->send($to, $default);
    }

    public function sendHousekeepingTaskCreated(string $to, string $staffName, string $taskTitle, string $roomNumber, string $priority, string $scheduledAt, string $hotel): array
    {
        if (!($this->settings->sms_on_housekeeping ?? true)) {
            return ['success' => false, 'message' => 'Housekeeping SMS disabled.'];
        }

        $default = "Hi {$staffName}, a new housekeeping task has been added at {$hotel}. Task: {$taskTitle}. Room: {$roomNumber}. Priority: {$priority}. Scheduled: {$scheduledAt}. Please check your tasks.";

        return $this->send($to, $default);
    }

    public function sendHousekeepingTaskCompleted(string $to, string $taskTitle, string $roomNumber, string $completedBy, string $hotel): array
    {
        if (!($this->settings->sms_on_room_chat ?? true)) {
            return ['success' => false, 'message' => 'Room chat SMS disabled.'];
        }

        $default = "Housekeeping task completed at {$hotel}. Task: {$taskTitle}. Room: {$roomNumber}. Completed by: {$completedBy}. Please review and confirm.";

        return $this->send($to, $default);
    }

    public function sendRoomServiceOrder(string $to, string $bookingNumber, string $roomNumber, string $itemsSummary, string $totalAmount): array
    {
        $hotel   = $this->hotelName;
        $message = "New room service order at {$hotel}. Room: {$roomNumber}, Booking: #{$bookingNumber}. Items: {$itemsSummary}. Total: {$totalAmount}. Please attend promptly.";
        return $this->send($to, $message);
    }

    public function testConnection(): array
    {
        try {
            $response = Http::timeout(10)->get(self::STATUS_URL, [
                'user_id' => $this->settings->sms_user_id,
                'api_key' => $this->settings->sms_api_key,
            ]);

            $body = $response->json();

            if (($body['status'] ?? '') === 'success') {
                $balance = $body['data']['acc_balance'] ?? null;
                return [
                    'success' => true,
                    'balance' => $balance,
                    'message' => 'Connected. Account balance: ' . ($balance !== null ? number_format($balance, 2) : 'N/A'),
                ];
            }

            return ['success' => false, 'message' => $body['message'] ?? 'Authentication failed.'];

        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function applyTemplate(?string $template, string $default, array $vars): string
    {
        if (empty(trim((string) $template))) {
            return $default;
        }
        return str_replace(array_keys($vars), array_values($vars), $template);
    }
}
