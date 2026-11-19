<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\KRABillingHeader;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use DateTime;
use Throwable;

class EtimsInvoices extends Command
{
    protected $signature = 'generate:invoice {invoiceId?}';
    protected $description = 'This Command helps in generating Invoice using KRA API';

    public function __construct()
    {
        parent::__construct();
    }

    public function handle()
    {
        $invoiceId = $this->argument('invoiceId');

        Log::info('[EtimsInvoices] Command started', [
            'invoice_id_argument' => $invoiceId ?? 'all',
            'started_at'           => now()->toDateTimeString(),
        ]);

        $startTime = microtime(true);

        try {
            $pendingInvoices = $this->fetchPendingInvoices($invoiceId);
        } catch (Throwable $e) {
            Log::error('[EtimsInvoices] Failed to fetch pending invoices', [
                'invoice_id_argument' => $invoiceId ?? 'all',
                'exception'           => $e->getMessage(),
                'trace'               => $e->getTraceAsString(),
            ]);
            return 1;
        }

        Log::info('[EtimsInvoices] Pending invoices fetched', [
            'count' => $pendingInvoices->count(),
        ]);

        if ($pendingInvoices->isEmpty()) {
            Log::info('[EtimsInvoices] No pending invoices found. Exiting.');
            return 0;
        }

        $successCount = 0;
        $failureCount = 0;

        foreach ($pendingInvoices as $invoice) {
            Log::info('[EtimsInvoices] Processing invoice', [
                'invoice_id' => $invoice->ID,
                'doc_no'     => $invoice->DocNo ?? null,
            ]);

            $jsonData = json_decode($invoice->KRAJsonFile, true);

            if (!$jsonData) {
                Log::error('[EtimsInvoices] Failed to decode KRAJsonFile', [
                    'invoice_id'    => $invoice->ID,
                    'doc_no'        => $invoice->DocNo ?? null,
                    'json_error'    => json_last_error_msg(),
                    'raw_payload'   => $invoice->KRAJsonFile,
                ]);
                $failureCount++;
                continue;
            }

            try {
                $result = $this->submitToApi($invoice, $jsonData);
                $result ? $successCount++ : $failureCount++;
            } catch (Throwable $e) {
                $failureCount++;
                Log::error('[EtimsInvoices] Unexpected exception while submitting invoice', [
                    'invoice_id' => $invoice->ID,
                    'doc_no'     => $invoice->DocNo ?? null,
                    'exception'  => $e->getMessage(),
                    'trace'      => $e->getTraceAsString(),
                ]);
            }
        }

        Log::info('[EtimsInvoices] Command finished', [
            'total'         => $pendingInvoices->count(),
            'success'       => $successCount,
            'failed'        => $failureCount,
            'duration_secs' => round(microtime(true) - $startTime, 2),
        ]);

        return 0;
    }

    protected function fetchPendingInvoices($invoiceId = null)
    {
        $query = KRABillingHeader::nolock()
            ->where('Docstatus', 'Pending')
            ->whereNull('KRAInvoiceNo')
            ->whereNull('KRASerialNo')
            ->whereNull('KRAQRCode');

        if ($invoiceId) {
            $query->where('ID', $invoiceId);
        }

        return $query->get();
    }

    /**
     * Submit invoice data to the KRA API.
     *
     * @param \App\Models\KRABillingHeader $invoice
     * @param array $jsonData
     * @return bool  true on success, false on failure
     */
    protected function submitToApi($invoice, $jsonData)
    {
        $baseUrl = rtrim(env('KRA_BASE_URL'), '/');
        $url     = "{$baseUrl}/invoices";

        Log::info('[EtimsInvoices] Submitting to KRA API', [
            'invoice_id' => $invoice->ID,
            'doc_no'     => $invoice->DocNo ?? null,
            'url'        => $url,
            'payload'    => $jsonData,
        ]);

        $requestStart = microtime(true);

        try {
            $response = Http::withBasicAuth(env('KRA_USERNAME'), env('KRA_PASSWORD'))
                ->timeout(600)
                ->post($url, $jsonData);
        } catch (Throwable $e) {
            Log::error('[EtimsInvoices] HTTP request threw exception', [
                'invoice_id' => $invoice->ID,
                'doc_no'     => $invoice->DocNo ?? null,
                'url'        => $url,
                'exception'  => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
            ]);
            return false;
        }

        $durationMs = round((microtime(true) - $requestStart) * 1000, 2);
        $rawBody    = $response->body();
        $responseData = $response->json();

        Log::info('[EtimsInvoices] KRA API response received', [
            'invoice_id'   => $invoice->ID,
            'doc_no'       => $invoice->DocNo ?? null,
            'http_status'  => $response->status(),
            'duration_ms'  => $durationMs,
            'headers'      => $response->headers(),
            'raw_body'     => $rawBody,
            'json'         => $responseData,
        ]);

        if (!$response->ok() || $response->status() !== 200) {
            Log::warning('[EtimsInvoices] KRA API returned non-success status', [
                'invoice_id'  => $invoice->ID,
                'doc_no'      => $invoice->DocNo ?? null,
                'http_status' => $response->status(),
            ]);
            $this->handleFailedSubmission($invoice, $responseData, $rawBody);
            return false;
        }

        if (!is_array($responseData) || !isset($responseData['data'])) {
            Log::error('[EtimsInvoices] KRA API response missing expected data block', [
                'invoice_id' => $invoice->ID,
                'doc_no'     => $invoice->DocNo ?? null,
                'raw_body'   => $rawBody,
            ]);
            $this->handleFailedSubmission($invoice, $responseData ?? [], $rawBody);
            return false;
        }

        $this->handleSuccessfulSubmission($invoice, $responseData);
        return true;
    }

    protected function handleSuccessfulSubmission($invoice, $responseData)
    {
        try {
            $scuReceiptDate = $responseData['data']['scuReceiptDate'] ?? null;
            $formattedDate  = null;

            if ($scuReceiptDate) {
                $parsed = DateTime::createFromFormat('YmdHis', $scuReceiptDate);
                if ($parsed === false) {
                    Log::warning('[EtimsInvoices] Could not parse scuReceiptDate', [
                        'invoice_id'      => $invoice->ID,
                        'doc_no'          => $invoice->DocNo ?? null,
                        'scuReceiptDate'  => $scuReceiptDate,
                    ]);
                } else {
                    $formattedDate = $parsed->format('Y-m-d H:i:s');
                }
            }

            KRABillingHeader::where('ID', $invoice->ID)->update([
                'DocStatus'          => 'Submitted',
                'KRAInvoiceNo'       => $responseData['data']['invoiceNo']              ?? null,
                'KRASerialNo'        => $responseData['data']['scdcId']                 ?? null,
                'KRAQRCode'          => $responseData['data']['invoiceVerificationUrl'] ?? null,
                'KRAInternalData'    => $responseData['data']['internalData']           ?? null,
                'KRASignature'       => $responseData['data']['signature']              ?? null,
                'KRAScuReceiptDate'  => $formattedDate,
                'KRAScuReceiptNo'    => $responseData['data']['scuReceiptNo']           ?? null,
                'SubmissionStatus'   => $responseData['message']                        ?? null,
            ]);

            Log::info('[EtimsInvoices] Invoice submitted successfully', [
                'invoice_id'      => $invoice->ID,
                'doc_no'          => $invoice->DocNo ?? null,
                'kra_invoice_no'  => $responseData['data']['invoiceNo'] ?? null,
                'scdc_id'         => $responseData['data']['scdcId']    ?? null,
                'scu_receipt_no'  => $responseData['data']['scuReceiptNo'] ?? null,
                'message'         => $responseData['message'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::error('[EtimsInvoices] Failed to persist successful submission', [
                'invoice_id' => $invoice->ID,
                'doc_no'     => $invoice->DocNo ?? null,
                'exception'  => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
                'response'   => $responseData,
            ]);
        }
    }

    protected function handleFailedSubmission($invoice, $responseData, $responseBody)
    {
        $statusCode = $responseData['statusCode'] ?? 'Error';
        $message    = $responseData['message']    ?? 'Unknown error';

        try {
            KRABillingHeader::where('ID', $invoice->ID)->update([
                'DocStatus'        => $statusCode,
                'SubmissionStatus' => $message,
            ]);
        } catch (Throwable $e) {
            Log::error('[EtimsInvoices] Failed to persist failed submission', [
                'invoice_id' => $invoice->ID,
                'doc_no'     => $invoice->DocNo ?? null,
                'exception'  => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
            ]);
        }

        Log::error('[EtimsInvoices] Invoice submission failed', [
            'invoice_id'    => $invoice->ID,
            'doc_no'        => $invoice->DocNo ?? null,
            'status_code'   => $statusCode,
            'message'       => $message,
            'response_body' => $responseBody,
            'parsed_json'   => $responseData,
        ]);
    }
}
