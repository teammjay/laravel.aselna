<?php

namespace App\Jobs;

use App\Models\UPCCodes;
use App\Services\CriticalErrorService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Jobs\Concerns\TrackableJob;

class UPCGenerateJob implements ShouldQueue
{
    use Queueable, TrackableJob {
        TrackableJob::withChain insteadof Queueable;
        Queueable::withChain as queueableWithChain;
    }

    public $timeout = 3000;

    protected $upcData;

    /**
     * Create a new job instance.
     */
    public function __construct($upcData)
    {
        $this->upcData = $upcData;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $this->updateTrackingRecord(['status' => 'processing', 'started_at' => now(), 'tags' => 'UPC Generate']);

        try {
            $upcData = $this->upcData;
            $store = $upcData['store'];
            $company_prefix = $upcData['company_prefix'];
            $product_number = $upcData['product_number'];
            $number_of_codes = $upcData['number_of_codes'];

            // UPC-A = company prefix + product number left-padded with zeros to fill 11 digits + check digit
            // e.g. prefix 869820 (6 digits) leaves 5 for the product number: 12 -> 00012, 234 -> 00234
            $productNumberLength = 11 - strlen($company_prefix);
            if ($productNumberLength < 1) {
                throw new \InvalidArgumentException("Company prefix {$company_prefix} is too long for a 12-digit UPC");
            }
            $maxProductNumber = (int) str_repeat('9', $productNumberLength);

            $upcCodes = [];
            // codes already made in this batch; the DB check below cannot see unsaved codes
            $generatedCodes = [];
            $numberCount = 0;
            $i = (int) $product_number;
            while ($numberCount < $number_of_codes) {
                if ($i > $maxProductNumber) {
                    throw new \RuntimeException("Product numbers ran out at {$maxProductNumber} for prefix {$company_prefix}: generated {$numberCount} of {$number_of_codes} codes");
                }
                $upcCodesExceptLastOne = $company_prefix . str_pad((string) $i, $productNumberLength, '0', STR_PAD_LEFT);
                // create check sum digit by this formula
                // The digits in odd positions are: 8, 0, 1, 1, 0, 9, their sum is 19, multiplied by 3 it is 57;
                //The digits in even positions (except the last one) are: 1, 0, 2, 1, 0, their sum is 4, added to the number above it is 61;
                //Dividing 61 by 10 gives us 1 as a remainder;
                //It is not zero, so subtracting it from 10 to get the check digit: 9.
                $checkSum = 0;
                for ($j = 0; $j < strlen($upcCodesExceptLastOne); $j++) {
                    $checkSum += $j % 2 === 0 ? $upcCodesExceptLastOne[$j] * 3 : $upcCodesExceptLastOne[$j];
                }
                $checkSum = $checkSum % 10;
                $checkSum = $checkSum === 0 ? 0 : 10 - $checkSum;
                $code = $upcCodesExceptLastOne . $checkSum;
                if (isset($generatedCodes[$code]) || UPCCodes::where('upc_code', $code)->exists()) {
                    $i++;
                    continue;
                }
                $generatedCodes[$code] = true;
                $upcCodes[] = [
                    'upc_code' => $code,
                    'product_number' => $i
                ];
                $i++;
                $numberCount++;
            }

            $lastSequenceId = UPCCodes::where('store', $store)->orderBy('sequence_id', 'desc')->first();
            $nextSequenceId = $lastSequenceId ? $lastSequenceId->sequence_id + 1 : 1;

            $bulkData = [];
            foreach ($upcCodes as $upcCode) {
                $bulkData[] = [
                    'id' => (string)\Illuminate\Support\Str::uuid(),
                    'upc_code' => $upcCode['upc_code'],
                    'company_prefix' => $company_prefix,
                    'product_number' => $upcCode['product_number'],
                    'sequence_id' => $nextSequenceId++,
                    'store' => $store,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            // upc_code is unique: a code another job saved after the check above is skipped, not an error
            $inserted = DB::transaction(function () use ($bulkData) {
                $inserted = 0;
                foreach (array_chunk($bulkData, 1000) as $chunk) {
                    $inserted += UPCCodes::insertOrIgnore($chunk);
                }
                return $inserted;
            });

            $skipped = count($bulkData) - $inserted;
            if ($skipped > 0) {
                Log::warning('UPC Generate Job skipped codes that already exist', [
                    'store' => $store,
                    'company_prefix' => $company_prefix,
                    'product_number' => $product_number,
                    'requested' => $number_of_codes,
                    'skipped' => $skipped,
                ]);
            }

            $this->updateTrackingRecord([
                'status' => 'completed',
                'output' => $skipped > 0 ? "Inserted {$inserted} codes, skipped {$skipped} that already exist" : null,
                'finished_at' => now()
            ]);
        }catch (\Throwable $e) {

            $this->updateTrackingRecord([
                'status' => 'failed',
                'output' => $e->getMessage(),
                'finished_at' => now()
            ]);

            CriticalErrorService::report('UPC Generate Job Failed', [
                'marketplace' => 'N/A',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ]);

            Log::error('Error: ' . $e->getMessage());

        }
    }
}
