<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ProcessKRAItemCodes extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'kra:process-item-codes';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process KRA items Code and update the Charge code in SCM';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        // Get the API URL, username, and password from the config file
        $baseUrl = config('kra.api_url');
        $username = config('kra.api_username');
        $password = config('kra.api_password');

        // Validate that all required configuration values are set
        if (empty($baseUrl) || empty($username) || empty($password)) {
            $this->error('API URL, username, or password is not set in the configuration.');
            return 1; // Exit with an error code
        }

        $apiUrl = rtrim($baseUrl, '/') . '/items';
        $attempt = 1;

        while (true) {
            // Execute the first stored procedure
            $items = DB::select('SET NOCOUNT ON; EXEC dbo.KRA_ItemCodeGeneration');

            if (empty($items)) {
                $this->info("No items found, retrying in 10 minutes...");
                sleep(600); // Wait 10 minutes
                $attempt++;
                continue; // Retry loop
            }

            foreach ($items as $item) {
                $itemArray = (array) $item;
                $concatenatedJson = $itemArray[''];
                $jsonArray = '[' . $concatenatedJson . ']';
                $decodedItems = json_decode($jsonArray, true);

                if (is_array($decodedItems)) {
                    foreach ($decodedItems as $decodedItem) {
                        try {
                            $response = Http::withBasicAuth($username, $password)
                                ->post($apiUrl, $decodedItem);

                            if ($response->successful()) {
                                $apiResponse = $response->json();

                                if (isset($apiResponse['data']['itemCode'])) {
                                    $itemCode = $apiResponse['data']['itemCode'];

                                    $getResponse = Http::withBasicAuth($username, $password)
                                        ->get($baseUrl . '/items/' . $itemCode);

                                    if ($getResponse->successful()) {
                                        $itemDetails = $getResponse->json();

                                        if (isset($itemDetails['name']) && isset($itemDetails['itemCode'])) {
                                            $name = $itemDetails['name'];
                                            $itemCode = $itemDetails['itemCode'];

                                            $status = '';
                                            $remark = '';

                                            try {
                                                $success = DB::statement('EXEC dbo.KRA_ItemCodeUpdate ?, ?, ?, ?', [
                                                    $name,
                                                    $itemCode,
                                                    &$status,
                                                    &$remark
                                                ]);

                                                if ($success && $status === 'Success') {
                                                    $this->info("Stored procedure executed successfully for Name: $name, ItemCode: $itemCode. Remark: $remark");
                                                } else {
                                                    $this->error("Stored procedure failed for Name: $name, ItemCode: $itemCode. Remark: $remark");
                                                }
                                            } catch (\Exception $e) {
                                                $this->error("Stored procedure failed for Name: $name, ItemCode: $itemCode. Error: " . $e->getMessage());
                                            }
                                        } else {
                                            $this->error("Required keys (name or itemCode) missing in GET response: " . json_encode($itemDetails));
                                        }
                                    } else {
                                        $this->error("GET request failed for itemCode: $itemCode");
                                    }
                                } else {
                                    $this->error("itemCode missing in API response: " . json_encode($apiResponse));
                                }
                            } else {
                                $this->error("API request failed for item: " . json_encode($decodedItem));
                            }
                        } catch (\Exception $e) {
                            $this->error("Exception during API request for item: " . json_encode($decodedItem));
                        }
                    }
                } else {
                    $this->error('Invalid JSON response from stored procedure.');
                }
            }

            break; // Exit loop after processing items
        }

        return 0;
    }
}
