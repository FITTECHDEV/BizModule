<?php

namespace App\Services\Scm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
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

        $outputJson = $this->callProcedure($procedure, $input);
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

    /**
     * Run the SP and return its @OutputJson.
     *
     * The SP can emit extra result sets before our final SELECT (for example a leftover debug
     * SELECT), and select() only reads the first one. So every result set is read until the
     * one holding output_json is found.
     */
    private function callProcedure(string $procedure, array $input): ?string
    {
        $pdo = DB::connection(config('services.scm.connection'))->getPdo();
        // NOCOUNT stops row-count messages from becoming extra result sets.
        $statement = $pdo->prepare(
            "SET NOCOUNT ON;
             DECLARE @out NVARCHAR(MAX);
             EXEC {$procedure} @InputJson = ?, @OutputJson = @out OUTPUT;
             SELECT @out AS output_json;"
        );
        $statement->execute([json_encode($input, JSON_THROW_ON_ERROR)]);

        $outputJson = null;
        do {
            try {
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $error) {
                // A result set with no columns (e.g. "active result contains no fields"): nothing to read.
                $rows = [];
            }
            foreach ($rows as $row) {
                if (array_key_exists('output_json', $row)) {
                    $outputJson = $row['output_json'];
                }
            }
        } while ($statement->nextRowset());

        return $outputJson;
    }
}