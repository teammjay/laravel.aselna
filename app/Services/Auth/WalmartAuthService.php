<?php

namespace App\Services\Auth;

use App\Services\CriticalErrorService;
use App\Utils\FileUtility;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use GuzzleHttp\Psr7\Request;

class WalmartAuthService
{
    protected $client;
    protected $clientId;
    protected $clientSecret;
    protected $endpoint;

    public function __construct($clientId, $clientSecret)
    {
        $this->client = new Client();
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->endpoint = env('WALMART_API_ENDPOINT');
    }

    /**
     * Returns a cached access token for these credentials, requesting a new one only when the
     * cached token is missing or about to expire. Requesting a token on every API call gets the
     * token endpoint throttled during bulk jobs, and a failed token request then looks like
     * an empty API response to callers.
     */
    public function authenticate()
    {
        $cacheKey = $this->tokenCacheKey();

        $cachedToken = Cache::get($cacheKey);
        if (!empty($cachedToken)) {
            return $cachedToken;
        }

        $data = $this->requestAccessToken();
        $accessToken = $data['access_token'] ?? null;

        if (empty($accessToken)) {
            return null;
        }

        // Walmart tokens live 900s; expire our copy a minute early so a token is never used right at its expiry.
        $expiresIn = (int) ($data['expires_in'] ?? 900);
        Cache::put($cacheKey, $accessToken, max($expiresIn - 60, 60));

        return $accessToken;
    }

    /**
     * Drops the cached token, e.g. after Walmart rejects it with a 401, so the next call fetches a fresh one.
     */
    public function forgetAccessToken(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    private function tokenCacheKey(): string
    {
        return 'walmart_access_token:' . sha1($this->endpoint . '|' . $this->clientId . '|' . $this->clientSecret);
    }

    private function requestAccessToken(): ?array
    {
        try {
            Log::info('Authenticating Walmart');
            Log::info('Client ID: ' . $this->clientId);
            Log::info('Endpoint: ' . $this->endpoint);
            $headers = [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
                'WM_SVC.NAME' => 'Walmart Marketplace',
                'WM_QOS.CORRELATION_ID' => uniqid(),
                'Authorization' => 'Basic ' . base64_encode("{$this->clientId}:{$this->clientSecret}"),
            ];
            $options = [
                //'verify' => false,
                'form_params' => [
                    'grant_type' => 'client_credentials',
                ],
            ];

            //Log::info("Headers: " . json_encode($headers));
            //Log::info("Options: " . json_encode($options));

            $request = new Request('POST', $this->endpoint . '/token', $headers);
            $res = $this->client->sendAsync($request, $options)->wait();
            Log::info('Response: ' . $res->getBody());

            $data = json_decode($res->getBody(), true);

            return is_array($data) ? $data : null;
        }catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Authentication Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['endpoint'=>$this->endpoint]);

            Log::error('Error: ' . $e->getMessage());

            return null;
        }
    }

    public function submitFeed($fileName, $feedType)
    {
        $client = new Client();
        $accessToken = $this->authenticate();
        Log::info('Access Token Created ' . $accessToken);

        $headers = [
            'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
            'WM_QOS.CORRELATION_ID' => uniqid(),
            'WM_SVC.NAME' => 'Walmart Service Name',
            'Accept' => 'application/json'
        ];

        $options = [
            'multipart' => [
                [
                    'name' => 'file',
                    'contents' => Utils::tryFopen($fileName, 'r'),
                    'filename' => $fileName,
                ]
            ]];
        $request = new Request('POST', $this->endpoint . '/feeds?feedType=' . $feedType, $headers);
        $res = $client->sendAsync($request, $options)->wait();

        return json_decode($res->getBody(), true);
    }

    public function getFeedStatus($feedId, $number_of_items = 150)
    {
        $accessToken = $this->authenticate();

        if (!isset($number_of_items)) {
            $number_of_items = 150;
        }

        $headers = [
            'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'WM_SVC.NAME' => 'Walmart Marketplace',
            'WM_QOS.CORRELATION_ID' => uniqid(),
        ];

        $request = new Request('GET', "{$this->endpoint}/feeds/{$feedId}?includeDetails=true&limit=" . $number_of_items, $headers);
        $response = $this->client->sendAsync($request)->wait();

        return json_decode($response->getBody(), true);
    }

    public function getOrders($last_order_time, $cursor, $limit = 100)
    {
        try {
            $accessToken = $this->authenticate();

            if (!$accessToken) {
                Log::error("Failed to retrieve Walmart API token.");
                return null;
            }

            $url = $this->endpoint . "/orders";
            $queryData = [];

            if (isset($cursor)) {
                parse_str(parse_url($cursor, PHP_URL_QUERY), $queryData);
            } else {
                $queryData = [
                    'createdStartDate' => $last_order_time,
                    'limit' => $limit
                ];
            }

            Log::info('Query Data: ' . json_encode($queryData));

            $response = $this->client->get($url, [
                'verify' => false,
                'headers' => [
                    'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'WM_SVC.NAME' => 'Walmart Marketplace',
                    'WM_QOS.CORRELATION_ID' => uniqid(),
                ],
                'query' => $queryData,
            ]);

            return json_decode($response->getBody(), true);
        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Order Sync failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['start_date' => $last_order_time]);

            return response()->json([
                'error' => 'Walmart API request failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function getOrderDetail($orderID)
    {
        try {
            $accessToken = $this->authenticate();

            if (!$accessToken) {
                Log::error("Failed to retrieve Walmart API token.");
                return null;
            }

            $url = $this->endpoint . "/orders/" . $orderID;

            $queryData = [
                'productInfo' => false,
                'replacementInfo' => false
            ];

            //Log::info('Query Data: ' . json_encode($queryData));

            $response = $this->client->get($url, [
                'verify' => false,
                'headers' => [
                    'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'WM_SVC.NAME' => 'Walmart Marketplace',
                    'WM_QOS.CORRELATION_ID' => uniqid(),
                ],
                'query' => $queryData,
            ]);

            return json_decode($response->getBody(), true);
        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Order Detail failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['order_id' => $orderID]);

            return response()->json([
                'error' => 'Walmart API request failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function shipOrder($purchaseOrderId, $data)
    {
        try {
            $client = new Client();
            $accessToken = $this->authenticate();

            $headers = [
                'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
                'WM_QOS.CORRELATION_ID' => uniqid(),
                'WM_SVC.NAME' => 'Walmart Service Name',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ];

            //Log::info('Order Data' . json_encode($data));

            $request = new Request('POST', "{$this->endpoint}/orders/{$purchaseOrderId}/shipping", $headers, json_encode($data));

            $res = $client->sendAsync($request)->wait();

            $response = json_decode($res->getBody(), true);
            //Log::info('Response from Walmart: ' . json_encode($response));
            return $response;

        } catch (RequestException $e) {
            // Log full error response (if available)
            if ($e->hasResponse()) {
                $status = $e->getResponse()->getStatusCode();
                $body = (string)$e->getResponse()->getBody();

                CriticalErrorService::report('Walmart Ship Order API Error', [
                    'marketplace' => 'Walmart',
                    'reason' => $body ?? 'Unknown',
                    'method' => __METHOD__
                ],['status' => $status]);

                Log::error("Walmart API error ({$status}): " . $body);
            } else {
                Log::error('Request error (no response): ' . $e->getMessage());
            }

        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Ship Order failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['purchase_order_id' => $purchaseOrderId]);

            Log::error('Error shipping order: ' . $e->getMessage());
        }
        return false;
    }

    public function cancelOrder($purchaseOrderId, $data)
    {
        try {
            $client = new Client();
            $accessToken = $this->authenticate();

            $headers = [
                'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'WM_SVC.NAME' => 'Walmart Marketplace',
                'WM_QOS.CORRELATION_ID' => uniqid(),
            ];

            //Log::info('Order Data' . json_encode($data));

            $request = new Request('POST', "{$this->endpoint}/orders/{$purchaseOrderId}/cancel", $headers, json_encode($data));
            $res = $client->sendAsync($request)->wait();
            $response = json_decode($res->getBody(), true);
            //Log::info('Response from Walmart: ' . json_encode($response));
            return $response;
        } catch (RequestException $e) {
            // Log full error response (if available)
            if ($e->hasResponse()) {
                $status = $e->getResponse()->getStatusCode();
                $body = (string)$e->getResponse()->getBody();
                Log::error("Walmart API error ({$status}): " . $body);

                CriticalErrorService::report('Walmart Cancel Order API Error', [
                    'marketplace' => 'Walmart',
                    'reason' => $body ?? 'Unknown',
                    'method' => __METHOD__
                ],['status' => $status]);
            } else {
                Log::error('Request error (no response): ' . $e->getMessage());
            }

        } catch (\Throwable $e) {
            Log::error('Error cancel order: ' . $e->getMessage());

            CriticalErrorService::report('Walmart Cancel Order failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['purchase_order_id' => $purchaseOrderId]);
        }
        return null;

    }

    public function refundOrder($purchaseOrderId, $data)
    {
        try {
            $client = new Client();
            $accessToken = $this->authenticate();

            $headers = [
                'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'WM_SVC.NAME' => 'Walmart Marketplace',
                'WM_QOS.CORRELATION_ID' => uniqid(),
            ];

            //Log::info('Order Data' . json_encode($data));

            $request = new Request('POST', "{$this->endpoint}/orders/{$purchaseOrderId}/refund", $headers, json_encode($data));
            $res = $client->sendAsync($request)->wait();
            $response = json_decode($res->getBody(), true);
            //Log::info('Response from Walmart: ' . json_encode($response));
            return $response;
        } catch (RequestException $e) {
            // Log full error response (if available)
            if ($e->hasResponse()) {
                $status = $e->getResponse()->getStatusCode();
                $body = (string)$e->getResponse()->getBody();

                CriticalErrorService::report('Walmart Refund Order API Error', [
                    'marketplace' => 'Walmart',
                    'reason' => $body ?? 'Unknown',
                    'method' => __METHOD__
                ],['status' => $status]);

                Log::error("Walmart API error ({$status}): " . $body);
            } else {
                Log::error('Request error (no response): ' . $e->getMessage());
            }

        } catch (\Throwable $e) {
            Log::error('Error refund order: ' . $e->getMessage());

            CriticalErrorService::report('Walmart Refund Order failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['purchase_order_id' => $purchaseOrderId]);
        }
        return null;

    }

    public function getItemSearch($upc)
    {
        try {
            $accessToken = $this->authenticate();

            if (!$accessToken) {
                Log::error("Failed to retrieve Walmart API token.");
                return null;
            }

            $url = $this->endpoint . "/items/walmart/search";
            $queryData = [
                'upc' => $upc
            ];

            Log::info('Query Data: ' . json_encode($queryData));

            $response = $this->client->get($url, [
                'verify' => false,
                'headers' => [
                    'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'WM_SVC.NAME' => 'Walmart Marketplace',
                    'WM_QOS.CORRELATION_ID' => uniqid(),
                ],
                'query' => $queryData,
            ]);

            Log::info("getItemSearch Response: " . $response->getBody());

            return json_decode($response->getBody(), true);
        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Item Search by upc failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['upc' => $upc]);

            return $error = [
                'error' => 'Walmart API request failed',
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Looks up one of this seller's items by SKU (GET /v3/items/{sku}).
     *
     * Unlike getItemSearch (a Walmart catalog search by UPC, not limited to this seller), this
     * answers "does this seller have this SKU on Walmart". The result keeps "not found" separate
     * from "the request failed", so callers never treat an API error as a missing item:
     *   ['found' => true,  'item' => [...ItemResponse row...]]
     *   ['found' => false]                       Walmart has no item with this SKU for the seller
     *   ['error' => '...', 'status' => int|null] token or HTTP failure; the result is unknown
     *
     * https://developer.walmart.com/us-marketplace/reference/getanitem
     */
    public function getItemBySku(string $sku, bool $retryOnUnauthorized = true): array
    {
        $accessToken = $this->authenticate();
        if (!$accessToken) {
            return ['error' => 'Failed to retrieve Walmart API token', 'status' => null];
        }

        try {
            $response = $this->client->get($this->endpoint . '/items/' . rawurlencode($sku), [
                'verify' => false,
                'http_errors' => false,
                'headers' => [
                    'WM_SEC.ACCESS_TOKEN' => $accessToken,
                    'Accept' => 'application/json',
                    'WM_SVC.NAME' => 'Walmart Marketplace',
                    'WM_QOS.CORRELATION_ID' => uniqid(),
                ],
            ]);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'status' => null];
        }

        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);

        if ($status === 401 && $retryOnUnauthorized) {
            $this->forgetAccessToken();
            return $this->getItemBySku($sku, false);
        }

        if ($status === 404) {
            return ['found' => false];
        }

        if ($status !== 200) {
            $message = $body['errors'][0]['description'] ?? $body['errors'][0]['code'] ?? ('HTTP ' . $status);
            return ['error' => $message, 'status' => $status];
        }

        $items = $body['ItemResponse'] ?? [];
        foreach ($items as $item) {
            if (isset($item['sku']) && strcasecmp($item['sku'], $sku) === 0) {
                return ['found' => true, 'item' => $item];
            }
        }

        return ['found' => false];
    }

    public function fetchStoreCategories($feedType, $version)
    {
        Log::info('Fetching Walmart categories');
        $accessToken = $this->authenticate();

        $headers = [
            'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'WM_SVC.NAME' => 'Walmart Marketplace',
            'WM_QOS.CORRELATION_ID' => uniqid(),
        ];

        $queryParams = [
            'feedType' => $feedType,
            'version' => $version
        ];

        // convert the query params to a query string
        $request = new Request('GET', "{$this->endpoint}/items/taxonomy?" . http_build_query($queryParams), $headers);
        $response = $this->client->sendAsync($request)->wait();

        $categories = json_decode($response->getBody(), true);
        Log::info('Walmart Categories fetched: ' . json_encode($categories));

        return $categories;
    }

    public function getProductSpecifications($feedType, $version, $categoryNameArr)
    {
        Log::info('Fetching Walmart Specificatrion');
        $accessToken = $this->authenticate();

        if (!is_array($categoryNameArr)) {
            $categoryNameArr = [$categoryNameArr];
        }

        $headers = [
            'WM_SEC.ACCESS_TOKEN' => "{$accessToken}",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'WM_SVC.NAME' => 'Walmart Marketplace',
            'WM_QOS.CORRELATION_ID' => uniqid(),
        ];

        $bodyParams = [
            'feedType' => $feedType,
            'version' => $version,
            'productTypes' => $categoryNameArr
        ];

        // convert the body params to JSON
        $request = new Request('POST', "{$this->endpoint}/items/spec", $headers, json_encode($bodyParams));
        $response = $this->client->sendAsync($request)->wait();

        $categories = json_decode($response->getBody(), true);

        return $categories;
    }
}
