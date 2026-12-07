<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;

class ZraController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    // ── Page ─────────────────────────────────────────────────────
    // ── Page ─────────────────────────────────────────────────────
    public function index()
    {
        $activeOffice = session('active_office_code', 'ZM');

        Log::info('[ZRA] index() loaded', ['activeOffice' => $activeOffice]);

        return view('zambia.index', compact('activeOffice'));
    }

    public function datatable(Request $request)
    {
        // $activeOffice = $request->query('office', session('active_office_code', 'ZM')); // TODO: re-enable for multi-country

        try {
            $query = DB::table('Bill_BillingDocumentHeader')
                // ->where('OfficeCode', $activeOffice) // TODO: re-enable for multi-country
                ->where(function ($q) {
                    $q->whereNull('IsDeleted')->orWhere('IsDeleted', 0);
                })
                ->select([
                    'DocNo',
                    'DocumentType',
                    DB::raw('PartyName as DebtorName'),
                    'DocDate',
                    'DocStatus',
                    DB::raw('IntgrationRemark as Remarks'),
                    DB::raw('Id as InvoiceId'),
                    'BillerPinTINNo',
                    'CustomerLicenseNo',
                    'BillingCurrency',
                    'TotalCharges',
                    'TotalTaxes',
                    'BillableTotalAmount',
                ]);

            return DataTables::of($query)
                ->addColumn('Action', function ($row) {
                    $edit = '<button onclick="editInvoice(\'' . $row->InvoiceId . '\',\'edit\')"
                            class="btn btn-xs btn-warning mr-1">
                            <i class="fas fa-edit"></i> Edit TPIN
                         </button>';

                    $retrigger = '<button onclick="editInvoice(\'' . $row->InvoiceId . '\',\'re-trigger\',\'' . $row->DocNo . '\')"
                                class="btn btn-xs btn-info">
                                <i class="fas fa-redo"></i> Re-trigger
                              </button>';

                    return $edit . $retrigger;
                })
                ->editColumn('DocDate', function ($row) {
                    return $row->DocDate ? \Carbon\Carbon::parse($row->DocDate)->format('d M Y') : '—';
                })
                ->editColumn('DocStatus', function ($row) {
                    $color = match (true) {
                        str_contains(strtolower($row->DocStatus), 'failed')    => 'danger',
                        str_contains(strtolower($row->DocStatus), 'pending')   => 'warning',
                        str_contains(strtolower($row->DocStatus), 'submitted') => 'success',
                        str_contains(strtolower($row->DocStatus), 'accepted')  => 'info',
                        default => 'secondary',
                    };
                    return '<span class="badge badge-' . $color . '">' . $row->DocStatus . '</span>';
                })
                ->rawColumns(['Action', 'DocStatus'])
                ->make(true);
        } catch (\Exception $e) {
            Log::error('[ZRA] datatable() failed', [
                // 'activeOffice' => $activeOffice,
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
            return response()->json(['error' => 'Failed to load invoice data.'], 500);
        }
    }

    // ── Stats ─────────────────────────────────────────────────────
    public function getStats(Request $request)
    {
        // $activeOffice = $request->query('office', session('active_office_code', 'ZM')); // TODO: re-enable for multi-country

        try {
            $stats = DB::table('Bill_BillingDocumentHeader')
                // ->where('OfficeCode', $activeOffice) // TODO: re-enable for multi-country
                ->where(function ($q) {
                    $q->whereNull('IsDeleted')->orWhere('IsDeleted', 0);
                })
                ->selectRaw("
                    SUM(CASE WHEN DocStatus LIKE '%Failed%'    THEN 1 ELSE 0 END) as Failed,
                    SUM(CASE WHEN DocStatus LIKE '%Pending%'   THEN 1 ELSE 0 END) as Pending,
                    SUM(CASE WHEN DocStatus LIKE '%Completed%' THEN 1 ELSE 0 END) as Submitted,
                    COUNT(*) as Total
                ")
                ->first();

            // Log::info('[ZRA] getStats() OK', [
            //     // 'activeOffice' => $activeOffice,
            //     'stats' => $stats,
            // ]);

            return response()->json([$stats]);
        } catch (\Exception $e) {
            Log::error('[ZRA] getStats() failed', [
                // 'activeOffice' => $activeOffice,
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
            return response()->json(['error' => 'Failed to fetch stats.'], 500);
        }
    }

    // ── Update Customer TPIN ──────────────────────────────────────
    public function updateInvoice(Request $request)
    {
        $request->validate([
            'InvoiceId'    => 'required',
            'ChangeOption' => 'required|string',
            'LevelOption'  => 'required|in:Master,Invoice',
            'OptionValue'  => 'required|string',
        ]);

        try {
            $result = DB::select('SET NOCOUNT ON; EXEC sp_ZRA_UpdateInvoice ?, ?, ?, ?', [
                $request->InvoiceId,
                $request->ChangeOption,
                $request->LevelOption,
                $request->OptionValue,
            ]);

            Log::info('[ZRA] updateInvoice() OK', [
                'InvoiceId'   => $request->InvoiceId,
                'LevelOption' => $request->LevelOption,
                'result'      => $result,
            ]);

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('[ZRA] updateInvoice() failed', [
                'InvoiceId' => $request->InvoiceId,
                'message'   => $e->getMessage(),
                'trace'     => $e->getTraceAsString(),
            ]);
            return response()->json(['error' => 'Failed to update TPIN.'], 500);
        }
    }

// ── Re-trigger ────────────────────────────────────────────────
// Calls sp_ARAP_ReTrigger, which deletes the invoice and rebuilds it from FITSCM via
// sp_ARAP_InvoiceValidation. On success the invoice is back at 'Pending RA Int.' and
// zra:sync-invoices builds a fresh JSON and pushes it on its next run.

public function reTrigger(string $docNo)
{
    try {
        Log::info('[ZRA] reTrigger() initiated', ['DocNo' => $docNo]);

        $invoice = DB::table('Bill_BillingDocumentHeader')
            ->where('DocNo', $docNo)
            ->where(function ($q) {
                $q->whereNull('IsDeleted')->orWhere('IsDeleted', 0);
            })
            ->first(['Id', 'DocStatus']);

        if (! $invoice) {
            return response()->json([[
                'Status'        => 'Failed',
                'Status_Remark' => "Invoice {$docNo} not found.",
            ]]);
        }

        // The SP deletes and rebuilds the invoice, so only allow Failed invoices.
        if (stripos((string) $invoice->DocStatus, 'failed') === false) {
            return response()->json([[
                'Status'        => 'Failed',
                'Status_Remark' => "Only Failed invoices can be re-triggered. Current status: {$invoice->DocStatus}",
            ]]);
        }

        $pdo  = DB::connection()->getPdo();
        $stmt = $pdo->prepare('
            SET NOCOUNT ON;
            DECLARE @Output nvarchar(max);
            EXEC dbo.sp_ARAP_ReTrigger @InvoiceID = ?, @Output = @Output OUTPUT;
            SELECT @Output AS SpOutput;
        ');
        $stmt->execute([(string) $invoice->Id]);

        // Walk every rowset and pick the one carrying SELECT @Output.
        $output = null;
        do {
            if ($stmt->columnCount() > 0) {
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (array_key_exists('SpOutput', $row)) {
                        $output = $row['SpOutput'];
                    }
                }
            }
        } while ($stmt->nextRowset());

        Log::info('[ZRA] reTrigger() raw SP output', ['DocNo' => $docNo, 'output' => $output]);

        // Shape: {"Status":"Success|Failed","Remarks":[{"Remark":"..."}]}
        $decoded = json_decode((string) $output, true);

        if (! is_array($decoded) || ! isset($decoded['Status'])) {
            Log::error('[ZRA] reTrigger() unexpected SP output', ['DocNo' => $docNo, 'output' => $output]);

            return response()->json([[
                'Status'        => 'Failed',
                'Status_Remark' => 'Unexpected response from sp_ARAP_ReTrigger. Check the logs.',
            ]]);
        }

        $remarks = collect($decoded['Remarks'] ?? [])
            ->pluck('Remark')
            ->filter()
            ->implode('; ');

        // Confirm against the database (the rebuilt invoice keeps the same Id).
        $afterStatus = DB::table('Bill_BillingDocumentHeader')
            ->where('Id', $invoice->Id)
            ->value('DocStatus');

        if (strcasecmp((string) $decoded['Status'], 'Success') === 0) {
            if (strcasecmp(trim((string) $afterStatus), 'Pending RA Int.') === 0) {
                $result = [[
                    'Status'        => 'Success',
                    'Status_Remark' => 'Queued for the next sync run.',
                ]];
            } else {
                Log::error('[ZRA] reTrigger() SP reported Success but status is unexpected', [
                    'DocNo' => $docNo, 'DocStatus' => $afterStatus,
                ]);
                $result = [[
                    'Status'        => 'Failed',
                    'Status_Remark' => 'Re-trigger reported success but the invoice status is "'
                        . ($afterStatus ?? 'missing') . '". Contact IT.',
                ]];
            }
        } else {
            $remark = $remarks !== '' ? $remarks : 'Re-trigger failed.';

            if ($afterStatus === null) {
                Log::error('[ZRA] reTrigger() invoice missing after failed re-trigger', [
                    'DocNo' => $docNo, 'remarks' => $remarks,
                ]);
                $remark .= ' (The invoice is no longer listed here. Contact IT.)';
            }

            $result = [['Status' => 'Failed', 'Status_Remark' => $remark]];
        }

        Log::info('[ZRA] reTrigger() done', ['DocNo' => $docNo, 'result' => $result]);

        return response()->json($result);
    } catch (\Exception $e) {
        Log::error('[ZRA] reTrigger() failed', [
            'DocNo'   => $docNo,
            'message' => $e->getMessage(),
            'trace'   => $e->getTraceAsString(),
        ]);
        return response()->json([
    'error' => config('app.debug') ? 'Re-trigger failed: ' . $e->getMessage() : 'Re-trigger failed.',
], 500);
    }
}

}
