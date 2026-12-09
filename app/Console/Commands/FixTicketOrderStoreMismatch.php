<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Repairs helpdesk tickets (hd_ticket) that were linked to an order from a different store
 * than the ticket's own store. Before the store check was added in
 * ProcessStoreMessageAccountJob::findRelatedOrder, an email could match another store's
 * order with the same order number.
 *
 * Dry run by default; pass --fix to write changes.
 */
class FixTicketOrderStoreMismatch extends Command
{
    protected $signature = 'tickets:fix-order-store-mismatch
                            {--store= : Only check tickets of this store id}
                            {--days= : Only check tickets dated within the last N days}
                            {--message-id=* : Only check tickets containing these email Message-IDs (repeatable or comma-separated)}
                            {--fix : Apply the changes (default is a dry run)}';

    protected $description = 'Relink helpdesk tickets that were matched to an order from another store';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');

        $query = Message::query()
            ->select('hd_ticket.*', 'o.store_id as wrong_order_store_id', 'o.customer_id as wrong_order_customer_id')
            ->join('order as o', 'o.id', '=', 'hd_ticket.related_order_id')
            ->whereColumn('o.store_id', '!=', 'hd_ticket.store_id');

        if ($this->option('store')) {
            $query->where('hd_ticket.store_id', $this->option('store'));
        }

        if ($this->option('days') !== null) {
            $days = (int) $this->option('days');
            if ($days < 1) {
                $this->error('--days must be a positive whole number.');
                return self::FAILURE;
            }
            $since = now()->subDays($days)->startOfDay();
            $query->where('hd_ticket.ticket_date', '>=', $since);
            $this->info('Only tickets dated on or after ' . $since->toDateTimeString() . '.');
        }

        $messageIds = collect($this->option('message-id'))
            ->flatMap(fn ($v) => explode(',', $v))
            ->map(fn ($v) => trim($v, " \t\n\r\0\x0B<>"))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (!empty($messageIds)) {
            // Match the ticket's first email or any email in its thread.
            $query->where(function ($q) use ($messageIds) {
                $q->whereIn('hd_ticket.message_id', $messageIds)
                    ->orWhereIn('hd_ticket.id', DB::table('hd_message')->select('ticket_id')->whereIn('message_id', $messageIds));
            });
            $this->info('Only tickets containing ' . count($messageIds) . ' given Message-ID(s).');
        }

        $tickets = $query->get();

        if ($tickets->isEmpty()) {
            $this->info('No tickets linked to another store\'s order.');
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($tickets as $ticket) {
            // Look for the real order in the ticket's own store, by the same number.
            $correctOrder = Order::with('orderOperation')
                ->where('store_id', $ticket->store_id)
                ->where(function ($q) use ($ticket) {
                    $q->where('order_id', $ticket->order_id)
                        ->orWhere('purchase_order_id', $ticket->order_id);
                })
                ->first();

            $changes = [];
            if ($correctOrder) {
                $changes['related_order_id'] = $correctOrder->id;
                $changes['order_id'] = $correctOrder->order_id;
                $changes['related_order_operation_id'] = $correctOrder->orderOperation->id ?? null;
                $newCustomerId = $correctOrder->customer_id;
                $action = 'relinked';
            } else {
                $changes['related_order_id'] = null;
                $changes['order_id'] = null;
                $changes['related_order_operation_id'] = null;
                $newCustomerId = $this->customerIdForEmail($ticket->ticket_email);
                $action = 'unlinked';
            }

            // Only replace the customer if it still is the one copied from the wrong order,
            // so manual corrections made since are kept.
            if ($newCustomerId && $ticket->customer_id == $ticket->wrong_order_customer_id) {
                $changes['customer_id'] = $newCustomerId;
                if ($ticket->ticket_user_id == $ticket->wrong_order_customer_id) {
                    $changes['ticket_user_id'] = $newCustomerId;
                }
            }

            $rows[] = [
                $ticket->ticket_code,
                $ticket->order_id,
                $action,
                $changes['related_order_id'] ?? '-',
                isset($changes['customer_id']) ? 'changed' : 'kept',
            ];

            if ($fix) {
                DB::table('hd_ticket')->where('id', $ticket->id)->update($changes + ['updated_at' => now()]);
                Log::info('tickets:fix-order-store-mismatch updated ticket', [
                    'ticket_id' => $ticket->id,
                    'ticket_code' => $ticket->ticket_code,
                    'old_related_order_id' => $ticket->related_order_id,
                    'old_customer_id' => $ticket->customer_id,
                    'changes' => $changes,
                ]);
            }
        }

        $this->table(['Ticket', 'Order #', 'Action', 'New related_order_id', 'Customer'], $rows);
        $this->info(count($rows) . ' ticket(s) ' . ($fix ? 'updated.' : 'would be updated. Re-run with --fix to apply.'));

        return self::SUCCESS;
    }

    private function customerIdForEmail(?string $email)
    {
        if (!$email) {
            return null;
        }

        $customer = Customer::select('customers.id')
            ->leftJoin('customer_emails as CE', 'CE.customer_id', '=', 'customers.id')
            ->where('customers.email', trim($email))
            ->orWhere('CE.email_address', trim($email))
            ->first();

        return $customer?->id;
    }
}
