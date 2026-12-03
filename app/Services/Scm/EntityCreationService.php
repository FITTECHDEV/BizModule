<?php

namespace App\Services\Scm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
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

        // TRY/CATCH hands back the real SQL error instead of an empty output.
        $sql = "SET NOCOUNT ON;
                DECLARE @out NVARCHAR(MAX);
                BEGIN TRY
                    EXEC {$procedure} @InputJson = ?, @OutputJson = @out OUTPUT;
                    SELECT @out AS output_json, CAST(NULL AS NVARCHAR(MAX)) AS sql_error;
                END TRY
                BEGIN CATCH
                    SELECT @out AS output_json,
                           CONCAT(ERROR_NUMBER(), ' | line ', ERROR_LINE(), ' | ', ERROR_PROCEDURE(), ' | ', ERROR_MESSAGE()) AS sql_error;
                END CATCH";

        $pdo = DB::connection(config('services.scm.connection'))->getPdo();
        $statement = $pdo->prepare($sql);
        $statement->execute([json_encode($input, JSON_THROW_ON_ERROR)]);

        // NOCOUNT only hides row counts. Any SELECT inside the SP is still a result set, and it would
        // come before ours, so read every result set until the one that carries output_json.
        [$outputJson, $sqlError] = $this->findOutput($statement);

        if ($sqlError !== null) {
            Log::error('SCM entity creation: SQL error inside the procedure', ['sql_error' => $sqlError]);
        }

        if ($outputJson === null) {
            throw new RuntimeException(
                'SCM procedure returned no output' . ($sqlError !== null ? ' (' . $sqlError . ')' : '')
            );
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
     * @return array{0: string|null, 1: string|null} [output_json, sql_error]
     */
    private function findOutput(\PDOStatement $statement): array
    {
        $outputJson = null;
        $sqlError = null;

        do {
            if ($statement->columnCount() === 0) {
                continue;
            }
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (array_key_exists('output_json', $row)) {
                    $outputJson = $row['output_json'];
                    $sqlError = $row['sql_error'] ?? null;
                    break 2;
                }
            }
        } while ($statement->nextRowset());

        return [$outputJson, $sqlError];
    }
}