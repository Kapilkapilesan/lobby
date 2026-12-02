<?php

namespace App\Console\Commands;

use App\Models\BookingGuest;
use App\Models\Customer;
use Illuminate\Console\Command;

class EncryptExistingCustomerData extends Command
{
    protected $signature   = 'privacy:encrypt-existing';
    protected $description = 'Encrypt sensitive PII fields for all existing customer and booking-guest records';

    private array $customerFields     = ['address', 'id_number', 'nationality', 'preferences'];
    private array $bookingGuestFields = ['id_number', 'nationality', 'address'];

    public function handle(): int
    {
        $this->info('Starting encryption of existing customer PII…');

        $this->encryptModel(Customer::class, $this->customerFields, 'customers');
        $this->encryptModel(BookingGuest::class, $this->bookingGuestFields, 'booking guests');

        $this->info('Done. All sensitive fields are now encrypted at rest.');
        return self::SUCCESS;
    }

    private function encryptModel(string $modelClass, array $fields, string $label): void
    {
        $total = $modelClass::count();
        $this->info("Processing {$total} {$label}…");

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $modelClass::chunk(100, function ($records) use ($fields, $bar) {
            foreach ($records as $record) {
                $updates = [];

                foreach ($fields as $field) {
                    $raw = $record->getRawOriginal($field);

                    if ($raw === null || $raw === '') {
                        continue;
                    }

                    // Skip if already encrypted (Laravel ciphertext is base64-encoded JSON starting with "eyJ")
                    if (str_starts_with($raw, 'eyJ')) {
                        continue;
                    }

                    // Reading through the cast and re-assigning forces Eloquent to encrypt on save
                    $updates[$field] = $record->$field;
                }

                if (!empty($updates)) {
                    $record->updateQuietly($updates);
                }

                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
    }
}
