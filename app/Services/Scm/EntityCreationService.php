<?php

namespace App\Services\Scm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class EntityCreationService
{
    // Only these keys are forwarded; the SP ignores anything else anyway.
    private const PAYLOAD_FIELDS = [
        'Activity', 'SubmittedBy', 'EntityType', 'OperationStatus', 'AccountStatus',
        'Code', 'Name', 'Address_Line1', 'Address_Line2', 'Address_City',
        'Address_State', 'Address_CountryCode', 'Address_Pin', 'FirstName',
        'LastName', 'PhoneNumbers', 'Email', 'Cont_Department', 'OperationType',
        'IndustryType', 'DebtorRefNo', 'VendorRefNo', 'AccountCompany', 'TaxID',
        'CreditLimit', 'CompanyType', 'CreditTerm', 'SalesPerson',
    ];

    /**
     * @return array{status: string, remarks: string[], ids: array<string, string|null>}
     */
    public function create(array $payload): array
    {
        $input = array_intersect_key($payload, array_flip(self::PAYLOAD_FIELDS));
        $procedure = config('services.scm.entity_procedure');

        Log::info('SCM entity creation: request', ['input' => $input]);

        // NOCOUNT stops row-count messages from becoming extra result sets.
        $rows = DB::connection(config('services.scm.connection'))->select(
            "SET NOCOUNT ON;
             DECLARE @out NVARCHAR(MAX);
             EXEC {$procedure} @InputJson = ?, @OutputJson = @out OUTPUT;
             SELECT @out AS output_json;",
            [json_encode($input, JSON_THROW_ON_ERROR)]
        );

        $outputJson = $rows[0]->output_json ?? null;
        if ($outputJson === null) {
            throw new RuntimeException('SCM procedure returned no output');
        }

        Log::info('SCM entity creation: response', ['output' => $outputJson]);

        $output = json_decode($outputJson, true, 512, JSON_THROW_ON_ERROR);

        return [
            'status' => $output['Status'] ?? 'Failed',
            'remarks' => array_column($output['Remarks'] ?? [], 'Remark'),
            'ids' => [
                'client_id' => $output['ClientID'] ?? null,
                'party_id' => $output['PartyID'] ?? null,
                'debtor_id' => $output['DebtorID'] ?? null,
                'vendor_id' => $output['VendorID'] ?? null,
            ],
        ];
    }
}