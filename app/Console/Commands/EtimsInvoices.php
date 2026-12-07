<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\KRABillingHeader;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

        if ($pendingInvoices->isEmpty()) {
            return 0;
        }

        $successCount = 0;
        $failureCount = 0;

        foreach ($pendingInvoices as $invoice) {
            $jsonData = json_decode($invoice->KRAJsonFile, true);

            if (!$jsonData) {
                $failureCount++;
                Log::error('[EtimsInvoices] Failed to decode KRAJsonFile', [
                    'invoice_id'  => $invoice->ID,
                    'doc_no'      => $invoice->DocNo ?? null,
                    'json_error'  => json_last_error_msg(),
                ]);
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

        // Single summary log only when there was at least one success
        if ($successCount > 0) {
            Log::info('[EtimsInvoices] Command finished', [
                'total'   => $pendingInvoices->count(),
                'success' => $successCount,
                'failed'  => $failureCount,
            ]);
        }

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

    protected function submitToApi($invoice, $jsonData)
    {
        $baseUrl = rtrim(env('KRA_BASE_URL'), '/');
        $url     = "{$baseUrl}/invoices";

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
            ]);
            return false;
        }

        $rawBody      = $response->body();
        $responseData = $response->json();

        if (!$response->ok() || $response->status() !== 200) {
            $this->handleFailedSubmission($invoice, $responseData, $rawBody);
            return false;
        }

        if (!is_array($responseData) || !isset($responseData['data'])) {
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
                if ($parsed !== false) {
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
                'invoice_id'     => $invoice->ID,
                'doc_no'         => $invoice->DocNo ?? null,
                'kra_invoice_no' => $responseData['data']['invoiceNo']    ?? null,
                'scdc_id'        => $responseData['data']['scdcId']       ?? null,
                'scu_receipt_no' => $responseData['data']['scuReceiptNo'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::error('[EtimsInvoices] Failed to persist successful submission', [
                'invoice_id' => $invoice->ID,
                'doc_no'     => $invoice->DocNo ?? null,
                'exception'  => $e->getMessage(),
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
            ]);
        }

        Log::error('[EtimsInvoices] Invoice submission failed', [
            'invoice_id'  => $invoice->ID,
            'doc_no'      => $invoice->DocNo ?? null,
            'status_code' => $statusCode,
            'message'     => $message,
        ]);
    }
}
