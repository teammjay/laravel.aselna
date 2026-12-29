<?php

namespace App\Utils;

use App\Constants\OrderOperationType;
use App\Models\AccountTransaction;
use App\Models\OrderOperation;
use App\Services\CriticalErrorService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SoapClient;
use Exception;

class EndicialabelService
{
    protected $client;
    protected $accountId;
    protected $passphrase;

    public function __construct()
    {
        $this->accountId = env('ENDICIA_ACCOUNT_ID');
        $this->passphrase = env('ENDICIA_PASSPHRASE');

        $this->client = new Client();
    }

    public function createLabel(array $request, $orderOperationId)
    {
        Log::info('Creating Endicia label with request: ' . json_encode($request));
        $xmlString = $this->buildXmlRequest($request,$orderOperationId);
        Log::info('Endicia Label Request XML: ' . $xmlString);
        //echo $xmlString;die;
        //return false;
        try {
            $response = $this->client->post('https://LabelServer.Endicia.com/LabelService/EwsLabelService.asmx', [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"www.envmgr.com/LabelService/GetPostageLabel"',
                ],
                'body' => $xmlString,
                'verify' => false,
            ]);

            $body = $response->getBody()->getContents();
            Log::info('Endicia Label Response XML: ' . $body);

            return $this->parseSoapResponse($body, $request, $orderOperationId);
        } catch (\Throwable $e) {
            // Handle SOAP request errors
            if ($e instanceof RequestException && $e->hasResponse()) {
                Log::error('SOAP Error Response: ' . $e->getResponse()->getBody()->getContents());
            }

            CriticalErrorService::report('Endicia create label failed', [
                'marketplace' => '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['operation_id' => $orderOperationId]);

            throw new Exception('Error creating label: ' . $e->getMessage());
        }
    }


    public function parseSoapResponse($response, $shippingDetail, $orderOperationId)
    {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response);

        if ($xml === false) {
            return ['error' => 'Failed to parse XML'];
        }

        $xml->registerXPathNamespace('ns', 'www.envmgr.com/LabelService');
        if($errorNode = $xml->xpath('//ns:ErrorMessage')){
            $errorMessage = (string)$errorNode[0];
            Log::error('Endicia Label Error Message: ' . $errorMessage);

            CriticalErrorService::report('Endicia Label Error Message', [
                'marketplace' => '',
                'reason' => $errorMessage ?? 'Unknown',
                'method' => __METHOD__
            ],['operation_id' => $orderOperationId,'shippingDetail' => $shippingDetail]);

            return ['error' => $errorMessage];
        }

        $base64Image = (string)$xml->xpath('//ns:Base64LabelImage')[0];
        $trackingNumber = (string)$xml->xpath('//ns:TrackingNumber')[0];
        $transactionCost = (string)$xml->xpath('//ns:FinalPostage')[0];
        $transactionID = (string)$xml->xpath('//ns:TransactionID')[0];
        $transactionDate = (string)$xml->xpath('//ns:TransactionDateTime')[0];

        Log::info('Tracking Number: ' . $trackingNumber);
        $orderOperation = OrderOperation::findOrFail($orderOperationId);

        /* create transaction entry*/
        if (env('APP_ENV') !== 'local') {
            $address = $shippingDetail['toAddress']['name'] . ' ' . $shippingDetail['toAddress']['address1'] . ' ' . $shippingDetail['toAddress']['address2'] . ' ' . $shippingDetail['toAddress']['city'] . ' ' . $shippingDetail['toAddress']['state'] . ' ' . $shippingDetail['toAddress']['postalCode'] . ' ' . $shippingDetail['toAddress']['country'];
            $transactionData = [
                'shipping_account_id' => $shippingDetail['account_info'],
                'store_id' => $shippingDetail['store_id'],
                'tracking_number' => $trackingNumber,
                'transaction_date' => date('Y-m-d H:i:s', strtotime($transactionDate)),
                'transaction_id' => $transactionID,
                'amount' => $transactionCost,
                'address' => $address,
                'canceled' => 0,
            ];

            AccountTransaction::updateOrCreate([
                'tracking_number' => $trackingNumber,
                'transaction_id' => $transactionID,
            ], $transactionData);
        }

        try {
            $imageData = base64_decode($base64Image);

            $operation_type = $orderOperation->operation_type;
            if (OrderOperationType::isReturn($operation_type)) {
                $imagePath = storage_path('app/public/labels/' . $trackingNumber . '.jpg');
            }else{
                $imagePath = storage_path('app/public/labels/' . $trackingNumber . '.txt');
            }
            file_put_contents($imagePath, $imageData);

            if (OrderOperationType::isReturn($operation_type)) {

                if (isset($shippingDetail['RubberStamp3'])) {
                    $this->generateStampImage($imagePath, $shippingDetail['RubberStamp3']);
                }

            }else {

                if (isset($shippingDetail['RubberStamp3'])) {
                    $this->generateStampText($imagePath,$imageData, $shippingDetail['RubberStamp3']);
                }

                if (isset($shippingDetail['RubberStamp4'])){
                    $this->generateStampText($imagePath,$imageData, $shippingDetail['RubberStamp4']);
                }

                $imageUrl = asset('storage/labels/' . $trackingNumber . '.txt');
                Log::info('Label image saved to: ' . $imageUrl);

                DB::connection('aselna_printer_db')->table('PrintJobs')->insert([
                    'id' => (string)Str::uuid(),
                    'fileName' => $trackingNumber . '.txt',
                    'filePath' => $imageUrl,
                    'status' => 'pending',
                    'createdAt' => now(),
                    'updatedAt' => now(),
                    'fileSize' => 0,
                    'printerId' => $shippingDetail['printerId'] ?? null,
                    'systemId' => $shippingDetail['systemId'] ?? null,
                ]);
            }


        } catch (\Throwable $e) {
            Log::error('Error saving label image: ' . $e->getMessage());

            CriticalErrorService::report('Error saving label image', [
                'marketplace' => '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['operation_id' => $orderOperationId,'shippingDetail' => $shippingDetail]);

            return ['error' => 'Failed to save label image'];
        }

        Log::info('Label image saved to: ' . json_encode($xml->xpath('//ns:LabelType')));

        return [
            'trackingNumber' => $trackingNumber,
            // 'labelType' => (string)$xml->xpath('//ns:LabelType')[0] ?? null,
            'error' => null,
        ];
    }

    private function generateStampText($filePath,$fileContent, $text)
    {
        // get the text from filePAth and add text one second last line
        try {
            if ($fileContent === false) {

                CriticalErrorService::report('Failed to read file content', [
                    'marketplace' => '',
                    'reason' => 'Failed to read file content',
                    'method' => __METHOD__
                ],['file_path' => $filePath]);

                throw new Exception('Failed to read file content');
            }

            $lines = explode("\n", trim($fileContent));
//            Log::info('Lines in file: ' . count($lines));
            if (count($lines) < 2) {
                throw new Exception('File does not contain enough lines to add stamp');
            }

            $lastLine = array_pop($lines);
            // Remove the last line from the array

            // Add the text to the second last line
            $lines[] = '^FO30,1016^FB507,5,3,L,0^A0N,30,30^FD';
            $lines[] = ' ' . $text;
            $lines[] = '^FS';

            $lines[] = $lastLine; // Add the last line back

            // Write the modified content back to the file
            file_put_contents($filePath, implode("\n", $lines));

//            Log::info('Added text directly to label image: ' . $filePath);
            return $filePath;
        } catch (\Throwable $e) {

            CriticalErrorService::report('Error editing label image', [
                'marketplace' => '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['file_path' => $filePath]);

            Log::error('Error editing label image: ' . $e->getMessage());
            throw $e;
        }
    }

    private function generateStampImage($imagePath, $text)
    {
        try {

            $mime = mime_content_type($imagePath);

            switch ($mime) {
                case 'image/jpeg':
                    $image = imagecreatefromjpeg($imagePath);
                    break;
                case 'image/png':
                case 'text/plain':
                    $image = imagecreatefrompng($imagePath);
                    break;
                case 'image/gif':
                    $image = imagecreatefromgif($imagePath);
                    break;
                default:
                    Log::error("Unsupported image type: $mime");
                    throw new Exception("Unsupported image type: $mime");
            }
            // Load the original image
            //$image = imagecreatefrompng($imagePath);
            if (!$image) {
                CriticalErrorService::report('Failed to load stamp image', [
                    'marketplace' => '',
                    'reason' => 'Failed to load image',
                    'method' => __METHOD__
                ],['image_path' => $imagePath]);

                throw new ExcepgenerateStampImagetion('Failed to load image');
            }

            // Get image dimensions
            $width = imagesx($image);
            $height = imagesy($image);

            // Set up text properties
            $textColor = imagecolorallocate($image, 0, 0, 0); // Black text
            $fontSize = 20;
            $fontFile = storage_path('app/fonts/arial.ttf');
            $x = 10;
            $y = $height - 5;

            if (!file_exists($fontFile)) {
                Log::info('Custom font file not found, using default font.');
                imagestring($image, 5, $x, $y, $text, $textColor);
            } else {
                Log::info('Custom font file found, using default font.');
                imagettftext($image, $fontSize, 0, $x, $y, $textColor, $fontFile, $text);
            }


            switch ($mime) {
                case 'image/jpeg':
                    imagejpeg($image, $imagePath);
                    break;
                case 'image/png':
                case 'text/plain':
                    imagepng($image, $imagePath);
                    break;
                case 'image/gif':
                    $image = imagegif($image, $imagePath);
                    break;
                default:
                    Log::error("Unsupported image type: $mime");
                    throw new Exception("Unsupported image type: $mime");
            }
            imagedestroy($image);

            Log::info('Added text directly to label image: ' . $imagePath);
            return $imagePath;
        } catch (\Throwable $e) {

            CriticalErrorService::report('Error editing label image', [
                'marketplace' => '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['image_path' => $imagePath]);

            Log::error('Error editing label image: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Safely add a child element with proper character escaping.
     */
    protected function addSafeChild(\SimpleXMLElement $parent, string $name, $value = null, ?string $namespace = null): \SimpleXMLElement
    {
        if ($value === null) {
            return $parent->addChild($name, null, $namespace);
        }

        $child = $parent->addChild($name, null, $namespace);
        $child[0] = (string)$value;
        return $child;
    }

    private function buildXmlRequest(array $shipmentDetails, $orderOperationId)
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"/>');
        $body = $xml->addChild('soap:Body', null, 'http://schemas.xmlsoap.org/soap/envelope/');
        $request = $body->addChild('GetPostageLabel', null, 'www.envmgr.com/LabelService');
        $labelRequest = $request->addChild('LabelRequest');

        // Outside production ask Endicia for a sample label, so no postage is charged.
        if (!app()->environment('production')) {
            $labelRequest->addAttribute('Test', 'YES');
        }
        if($shipmentDetails['MailpieceShape'] == 'Letter') {
            $labelRequest->addAttribute('LabelType', 'DestinationConfirm');
        }
        $labelRequest->addAttribute('ImageFormat', $shipmentDetails['labelFormat']);
        $labelRequest->addAttribute('LabelSize', $shipmentDetails['label_size']);
        $labelRequest->addAttribute('ImageResolution', $shipmentDetails['image_resolution'] ?? '203');
        $labelRequest->addAttribute('ImageRotation', $shipmentDetails['ImageRotation'] ?? 'Rotate180');
        if (isset($shipmentDetails['label_type'])) {
            $labelRequest->addAttribute('LabelType', $shipmentDetails['label_type']);
        }

        /*if($shipmentDetails['labelFormat'] == 'ZPLII'){
            $shipmentDetails['MailpieceShape'] = 'Parcel';
        }*/

        $this->addSafeChild($labelRequest, 'RequesterID', $shipmentDetails['requesterId'] ?? null);
        $this->addSafeChild($labelRequest, 'AccountID', $shipmentDetails['accountId'] ?? null);
        $this->addSafeChild($labelRequest, 'PassPhrase', $shipmentDetails['passPhrase'] ?? null);

        $this->addSafeChild($labelRequest, 'MailClass', $shipmentDetails['MailClass'] ?? null);
        $this->addSafeChild($labelRequest, 'MailpieceShape', $shipmentDetails['MailpieceShape'] ?? 'Package');
        $this->addSafeChild($labelRequest, 'WeightOz', $shipmentDetails['weight']['value'] ?? null);

        /*if($shipmentDetails['MailpieceShape'] == 'Letter'){
            $shipmentDetails['non_machinable'] = 0;
        }else if($shipmentDetails['MailpieceShape'] == 'Flat'){
            $shipmentDetails['non_machinable'] = 1;
        }*/

//        $labelRequest->addChild('MailpieceShape','');

        $this->addSafeChild($labelRequest, 'PartnerTransactionID', $shipmentDetails['transactionId'] ?? null);

        //if($shipmentDetails['MailpieceShape'] != 'Parcel') {
        $this->addSafeChild($labelRequest, 'Machinable', ($shipmentDetails['non_machinable'] ?? 0) == 0 ? 'TRUE' : 'FALSE');
        //}

        //if ($shipmentDetails['dimensions'] && ($shipmentDetails['MailpieceShape'] == 'Flat' || $shipmentDetails['MailpieceShape'] == 'Parcel')) {
        //}
        $mailpieceShape = (string) ($shipmentDetails['MailpieceShape'] ?? '');
        // Priority Mail Flat Rate Envelope is priced by envelope type, so Endicia must not receive MailpieceDimensions.
        $isPriorityFlatRateEnvelope = strcasecmp((string) ($shipmentDetails['MailClass'] ?? ''), 'Priority') === 0
            && strcasecmp($mailpieceShape, 'FlatRateEnvelope') === 0;

        if (!empty($shipmentDetails['dimensions']) && $mailpieceShape != 'Letter' && !$isPriorityFlatRateEnvelope) {
            $dimensions = $labelRequest->addChild('MailpieceDimensions');
            $this->addSafeChild($dimensions, 'Length', $shipmentDetails['dimensions']['length'] ?? null);
            $this->addSafeChild($dimensions, 'Width', $shipmentDetails['dimensions']['width'] ?? null);
            $this->addSafeChild($dimensions, 'Height', $shipmentDetails['dimensions']['height'] ?? null);
        }

        if (!empty($shipmentDetails['fromAddress'])) {
            $this->addSafeChild($labelRequest, 'FromName', $shipmentDetails['fromAddress']['name'] ?? null);
            $this->addSafeChild($labelRequest, 'FromCompany', $shipmentDetails['fromAddress']['company'] ?? '');
            $this->addSafeChild($labelRequest, 'FromAddress1', $shipmentDetails['fromAddress']['address1'] ?? null);
            if (isset($shipmentDetails['fromAddress']['address2']) && $shipmentDetails['fromAddress']['address2'] !== '') {
                $this->addSafeChild($labelRequest, 'FromAddress2', $shipmentDetails['fromAddress']['address2']);
            }
            if (isset($shipmentDetails['fromAddress']['address3']) && $shipmentDetails['fromAddress']['address3'] !== '') {
                $this->addSafeChild($labelRequest, 'FromAddress3', $shipmentDetails['fromAddress']['address3']);
            }
            $this->addSafeChild($labelRequest, 'FromCity', $shipmentDetails['fromAddress']['city'] ?? null);
            $this->addSafeChild($labelRequest, 'FromState', $shipmentDetails['fromAddress']['state'] ?? null);
            $this->addSafeChild($labelRequest, 'FromPostalCode', $shipmentDetails['fromAddress']['postalCode'] ?? null);
        }

        if (!empty($shipmentDetails['toAddress'])) {
            if(isset($shipmentDetails['is_return']) && $shipmentDetails['is_return'] != ''){
                $this->addSafeChild($labelRequest, 'ToCompany', $shipmentDetails['toAddress']['company'] ?? '');
                $this->addSafeChild($labelRequest, 'ToName', $shipmentDetails['toAddress']['name'] ?? null);
            }else{
                $this->addSafeChild($labelRequest, 'ToCompany', $shipmentDetails['toAddress']['name'] ?? '');
            }

//            $labelRequest->addChild('', $shipmentDetails['toAddress']['company'] ?? '');
            $this->addSafeChild($labelRequest, 'ToAddress1', $shipmentDetails['toAddress']['address1'] ?? null);
            if (isset($shipmentDetails['toAddress']['address2']) && $shipmentDetails['toAddress']['address2'] !== '') {
                $this->addSafeChild($labelRequest, 'ToAddress2', $shipmentDetails['toAddress']['address2']);
            }
            if (isset($shipmentDetails['toAddress']['address3']) && $shipmentDetails['toAddress']['address3'] !== '') {
                $this->addSafeChild($labelRequest, 'ToAddress3', $shipmentDetails['toAddress']['address3']);
            }
            $this->addSafeChild($labelRequest, 'ToCity', $shipmentDetails['toAddress']['city'] ?? null);
            $this->addSafeChild($labelRequest, 'ToState', $shipmentDetails['toAddress']['state'] ?? null);
            $this->addSafeChild($labelRequest, 'ToPostalCode', $shipmentDetails['toAddress']['postalCode'] ?? null);
        }

        if (isset($shipmentDetails['returnAddress'])) {
//            $labelRequest->addChild('ReturnName', $shipmentDetails['returnAddress']['name']);
//            $labelRequest->addChild('ReturnCompany', $shipmentDetails['returnAddress']['company'] ?? '');
//            $labelRequest->addChild('ReturnAddress1', $shipmentDetails['returnAddress']['address1']);
//            $labelRequest->addChild('ReturnToCity', $shipmentDetails['returnAddress']['city']);
//            $labelRequest->addChild('ReturnToState', $shipmentDetails['returnAddress']['state']);
//            $labelRequest->addChild('ReturnToCountryCode', $shipmentDetails['returnAddress']['countryCode']);
//            $labelRequest->addChild('ReturnToPostalCode', $shipmentDetails['returnAddress']['postalCode']);
            $this->addSafeChild($labelRequest, 'ReturnName', $shipmentDetails['fromAddress']['name'] ?? null);
            $this->addSafeChild($labelRequest, 'ReturnCompany', $shipmentDetails['fromAddress']['company'] ?? '');
            $this->addSafeChild($labelRequest, 'ReturnAddress1', $shipmentDetails['fromAddress']['address1'] ?? null);
            if (isset($shipmentDetails['fromAddress']['address2']) && $shipmentDetails['fromAddress']['address2'] !== '') {
                $this->addSafeChild($labelRequest, 'ReturnAddress2', $shipmentDetails['fromAddress']['address2']);
            }
            if (isset($shipmentDetails['fromAddress']['address3']) && $shipmentDetails['fromAddress']['address3'] !== '') {
                $this->addSafeChild($labelRequest, 'ReturnAddress3', $shipmentDetails['fromAddress']['address3']);
            }
            $this->addSafeChild($labelRequest, 'ReturnToCity', $shipmentDetails['fromAddress']['city'] ?? null);
            $this->addSafeChild($labelRequest, 'ReturnToState', $shipmentDetails['fromAddress']['state'] ?? null);
            $this->addSafeChild($labelRequest, 'ReturnToPostalCode', $shipmentDetails['fromAddress']['postalCode'] ?? null);
        }

        if (isset($shipmentDetails['RubberStamp1'])) {
            $this->addSafeChild($labelRequest, 'RubberStamp1', $shipmentDetails['RubberStamp1']);
        }
        if (isset($shipmentDetails['RubberStamp2'])) {
            $this->addSafeChild($labelRequest, 'RubberStamp2', $shipmentDetails['RubberStamp2']);
        }

        $orderOperation = OrderOperation::findOrFail($orderOperationId);
        $operation_type = $orderOperation->operation_type;

        if (OrderOperationType::isReturn($operation_type)) {
            if (isset($shipmentDetails['RubberStamp3'])) {
                $this->addSafeChild($labelRequest, 'RubberStamp3', $shipmentDetails['RubberStamp3']);
            }
        }

        return $xml->asXML();
    }

    public function cancelLabel(array $request)
    {
        $xmlString = $this->buildCancelXmlRequest($request);
        Log::info('Endicia Cancel Label Request XML: ' . $xmlString);

        try {
            $response = $this->client->post('https://LabelServer.Endicia.com/LabelService/EwsLabelService.asmx', [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"www.envmgr.com/LabelService/GetRefund"',
                ],
                'body' => $xmlString,
                'verify' => false,
            ]);

            $body = $response->getBody()->getContents();
            Log::info('Endicia Label Response XML: ' . $body);

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body);

            if ($xml === false) {
                return ['error' => 'Failed to parse XML'];
            }

            $xml->registerXPathNamespace('ns', 'www.envmgr.com/LabelService');

            //$refundNode = (string)$xml->xpath('//ns:Refund')[0];
            $RequestID = (string)$xml->xpath('//ns:RequestID')[0];
            $RefundStatus = (string)$xml->xpath('//ns:RefundStatus')[0];
            $Message = $xml->xpath('//ns:RefundStatusMessage');
            $refundStatusMessage = isset($Message[0]) ? (string)$Message[0] : null;
            Log::info('Endicia Label Response Parser: ' . json_encode($RequestID));
            Log::info('Endicia Label Response Parser: ' . json_encode($RefundStatus));
            Log::info('Endicia Label Response Parser: ' . json_encode($Message));
            $returnData = [
                'status' => $RefundStatus,
                'requestID' => $RequestID,
                'message' => $refundStatusMessage
            ];

            Log::info('Return Data: ' . json_encode($returnData));

            return $returnData;

        } catch (\Throwable $e) {
            // Handle SOAP request errors
            if ($e instanceof RequestException && $e->hasResponse()) {

                CriticalErrorService::report('Cancel label soap error', [
                    'marketplace' => '',
                    'reason' => $e->getResponse()->getBody()->getContents() ?? 'Unknown',
                    'method' => __METHOD__
                ]);

                Log::error('SOAP Error Response: ' . $e->getResponse()->getBody()->getContents());
            }
//            throw new Exception('Error creating label: ' . $e->getMessage());

            Log::info('Return Data Error: ' . json_encode($e->getMessage()));
        }

        return false;
    }

    private function buildCancelXmlRequest(array $labelDetails)
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"/>');
        $body = $xml->addChild('soap:Body', null, 'http://schemas.xmlsoap.org/soap/envelope/');
        $request = $body->addChild('GetRefund', null, 'www.envmgr.com/LabelService');
        $labelRequest = $request->addChild('RefundRequest');

        $this->addSafeChild($labelRequest, 'RequesterID', $labelDetails['requesterId'] ?? null);
        $this->addSafeChild($labelRequest, 'RequestID', $labelDetails['requestId'] ?? null);
        $CertifiedIntermediary = $labelRequest->addChild('CertifiedIntermediary');

        $this->addSafeChild($CertifiedIntermediary, 'AccountID', $labelDetails['accountId'] ?? null);
        $this->addSafeChild($CertifiedIntermediary, 'PassPhrase', $labelDetails['passPhrase'] ?? null);

        $picNumbers = $labelRequest->addChild('PicNumbers');
        $this->addSafeChild($picNumbers, 'PicNumber', $labelDetails['pic_no'] ?? null);

        //$transactionIDs = $labelRequest->addChild('TransactionIds');
        //$transactionIDs->addChild('TransactionId', $labelDetails['transaction_id']);

        return $xml->asXML();

    }

    public function getAccountStatus(array $request)
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"/>');
        $body = $xml->addChild('soap:Body', null, 'http://schemas.xmlsoap.org/soap/envelope/');
        $xmlrequest = $body->addChild('GetAccountStatus', null, 'www.envmgr.com/LabelService');
        $labelRequest = $xmlrequest->addChild('AccountStatusRequest');

        $this->addSafeChild($labelRequest, 'RequesterID', $request['requesterId'] ?? null);
        $this->addSafeChild($labelRequest, 'RequestID', (string) Str::uuid());
        $CertifiedIntermediary = $labelRequest->addChild('CertifiedIntermediary');

        $this->addSafeChild($CertifiedIntermediary, 'AccountID', $request['accountId'] ?? null);
        $this->addSafeChild($CertifiedIntermediary, 'PassPhrase', $request['passPhrase'] ?? null);

        $xmlString = $xml->asXML();
        Log::info('Endicia Purchase Credit Request XML: ' . $xmlString);

        try {
            $response = $this->client->post('https://LabelServer.Endicia.com/LabelService/EwsLabelService.asmx', [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"www.envmgr.com/LabelService/GetAccountStatus"',
                ],
                'body' => $xmlString,
                'verify' => false,
            ]);

            $body = $response->getBody()->getContents();
            Log::info('Endicia Account Status Response XML: ' . $body);

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body);

            if ($xml === false) {
                return ['error' => 'Failed to parse XML'];
            }

            $xml->registerXPathNamespace('ns', 'www.envmgr.com/LabelService');

            $status = (string)$xml->xpath('//ns:Status')[0];
            $errorMessage = '';
            if($status > 0) {
                $errorMessage = (string)$xml->xpath('//ns:ErrorMessage')[0];
            }
            $RequestID = (string)$xml->xpath('//ns:RequestID')[0];
            $PostageBalance = (string)$xml->xpath('//ns:CertifiedIntermediary/ns:PostageBalance')[0];

            $returnData = [
                'status' => $status,
                'requestID' => $RequestID,
                'message' => $errorMessage,
                'postageBalance'  => $PostageBalance
            ];

            Log::info('Account Status Data: ' . json_encode($returnData));

            return $returnData;

        } catch (\Throwable $e) {
            // Handle SOAP request errors
            if ($e instanceof RequestException && $e->hasResponse()) {
                Log::error('SOAP Error Response: ' . $e->getResponse()->getBody()->getContents());
            }
//            throw new Exception('Error creating label: ' . $e->getMessage());

            CriticalErrorService::report('Endicia credit limit api error', [
                'marketplace' => '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ]);

            Log::info('Return Data Error: ' . json_encode($e->getMessage()));
        }

        return false;
    }

    public function purchaseCredit(array $request)
    {
        $xmlString = $this->buildPurchaseCreditXmlRequest($request);
        Log::info('Endicia Purchase Credit Request XML: ' . $xmlString);

        try {
            $response = $this->client->post('https://LabelServer.Endicia.com/LabelService/EwsLabelService.asmx', [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"www.envmgr.com/LabelService/BuyPostage"',
                ],
                'body' => $xmlString,
                'verify' => false,
            ]);

            $body = $response->getBody()->getContents();
            Log::info('Endicia Credit Response XML: ' . $body);

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body);

            if ($xml === false) {
                return ['error' => 'Failed to parse XML'];
            }

            $xml->registerXPathNamespace('ns', 'www.envmgr.com/LabelService');

            $status = (string)$xml->xpath('//ns:Status')[0];
            $errorMessage = '';
            if($status > 0) {
                $errorMessage = (string)$xml->xpath('//ns:ErrorMessage')[0];
            }
            $RequestID = (string)$xml->xpath('//ns:RequestID')[0];

            $returnData = [
                'status' => $status,
                'requestID' => $RequestID,
                'message' => $errorMessage
            ];

            Log::info('Return Data: ' . json_encode($returnData));

            return $returnData;

        } catch (\Throwable $e) {
            // Handle SOAP request errors
            if ($e instanceof RequestException && $e->hasResponse()) {
                Log::error('SOAP Error Response: ' . $e->getResponse()->getBody()->getContents());
            }
//            throw new Exception('Error creating label: ' . $e->getMessage());

            CriticalErrorService::report('Endicia purchase credit limit api error', [
                'marketplace' => '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ]);

            Log::info('Return Data Error: ' . json_encode($e->getMessage()));
        }

    }

    private function buildPurchaseCreditXmlRequest(array $labelDetails)
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"/>');
        $body = $xml->addChild('soap:Body', null, 'http://schemas.xmlsoap.org/soap/envelope/');
        $request = $body->addChild('BuyPostage', null, 'www.envmgr.com/LabelService');
        $labelRequest = $request->addChild('RecreditRequest');

        $this->addSafeChild($labelRequest, 'RequesterID', $labelDetails['requesterId'] ?? null);
        $this->addSafeChild($labelRequest, 'RequestID', (string) Str::uuid());
        $CertifiedIntermediary = $labelRequest->addChild('CertifiedIntermediary');

        $this->addSafeChild($CertifiedIntermediary, 'AccountID', $labelDetails['accountId'] ?? null);
        $this->addSafeChild($CertifiedIntermediary, 'PassPhrase', $labelDetails['passPhrase'] ?? null);

        $this->addSafeChild($labelRequest, 'RecreditAmount',$labelDetails['credit'] ?? null);

        return $xml->asXML();

    }

    public function getTransactionLists(array $request)
    {
        $xmlString = $this->buildTransactionListXmlRequest($request);
        Log::info('Endicia Transaction Request XML: ' . $xmlString);

        try {
            $response = $this->client->post('https://labelserver.endicia.com/LabelService/EwsLabelService.asmx', [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"www.envmgr.com/LabelService/GetTransactionsListing"',
                ],
                'body' => $xmlString,
                'verify' => false,
            ]);

            $body = $response->getBody()->getContents();
            Log::info('Endicia Transaction Response XML: ' . $body);

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body);

            if ($xml === false) {
                return ['error' => 'Failed to parse XML'];
            }

            $xml->registerXPathNamespace('ns', 'www.envmgr.com/LabelService');

            $status = (string)$xml->xpath('//ns:Status')[0];
            $errorMessage = '';
            if($status > 0) {
                $errorMessage = (string)$xml->xpath('//ns:ErrorMessage')[0];
            }
            $transactionResult = $xml->xpath('//ns:TransactionsResults');

            $returnData = [
                'status' => $status,
                //'requestID' => $RequestID,
                'message' => $errorMessage,
                'transactionResult' => $transactionResult
            ];

            //Log::info('Return Data: ' . json_encode($returnData));

            return $returnData;

        } catch (\Throwable $e) {
            // Handle SOAP request errors
            if ($e instanceof RequestException && $e->hasResponse()) {
                Log::error('SOAP Error Response: ' . $e->getResponse()->getBody()->getContents());
            }
//            throw new Exception('Error creating label: ' . $e->getMessage());

            CriticalErrorService::report('Endicia fetch transaction list api error', [
                'marketplace' => '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ]);

            Log::info('Return Data Error: ' . json_encode($e->getMessage()));
        }
    }

    private function buildTransactionListXmlRequest(array $transDetails)
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"/>');
        $body = $xml->addChild('soap:Body');
        $transactionlist = $body->addChild('GetTransactionsListing', null,'www.envmgr.com/LabelService');
        $labelRequest = $transactionlist->addChild('GetTransactionsListingRequest');

        $this->addSafeChild($labelRequest, 'RequesterID', $transDetails['requesterId'] ?? null);
        $this->addSafeChild($labelRequest, 'RequestID', (string) Str::uuid());
        $CertifiedIntermediary = $labelRequest->addChild('CertifiedIntermediary');

        $this->addSafeChild($CertifiedIntermediary, 'AccountID', $transDetails['accountId'] ?? null);
        $this->addSafeChild($CertifiedIntermediary, 'PassPhrase', $transDetails['passPhrase'] ?? null);
        $endTime = $transDetails['filter_end_date'];
        $startTime = $transDetails['filter_start_date'];
       //echo $startTime.'<br>';
        //echo $endTime;die;
        $options = $labelRequest->addChild('RequestOptions');
        $options->addAttribute('StartDateTime', date('m/d/Y H:i:s A',strtotime($startTime)));
        $options->addAttribute('EndDateTime', date('m/d/Y H:i:s A',strtotime($endTime)));
        $options->addAttribute('TransactionType', 'PRINTS');
        /*$picNum = $labelRequest->addChild('TransactionIDs');

        if(isset($transDetails['transactions']) && !empty($transDetails['transactions'])){
            foreach($transDetails['transactions'] as $transaction){
                $picNum->addChild('TransactionID', $transaction);
            }
        }*/

        $this->addSafeChild($labelRequest, 'IncludeTracking', 'Y');
        return $xml->asXML();

    }

    public function getStatusRequest(array $request)
    {
        $xmlString = $this->buildStatusRequestXML($request);
        Log::info('Endicia Status Request XML: ' . $xmlString);

        try {
            $response = $this->client->post('https://labelserver.endicia.com/LabelService/EwsLabelService.asmx', [
                'headers' => [
                    'Content-Type' => 'text/xml; charset=utf-8',
                    'SOAPAction' => '"www.envmgr.com/LabelService/StatusRequest"',
                ],
                'body' => $xmlString,
                'verify' => false,
            ]);

            $body = $response->getBody()->getContents();
            Log::info('Endicia Status Request Response XML: ' . $body);

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body);

            if ($xml === false) {
                return ['error' => 'Failed to parse XML'];
            }

            $xml->registerXPathNamespace('ns', 'www.envmgr.com/LabelService');

            $responsestatus = (string)$xml->xpath('//ns:Status')[0];
            $errorMessage = '';
            if($responsestatus > 0) {
                $errorMessage = (string)$xml->xpath('//ns:ErrorMessage')[0];
            }
            $transactionResult = $xml->xpath('//ns:StatusResponse');

            $statuses = [];
            foreach ($transactionResult as $status) {
                $statuses[] = [
                    'tracking_number'        => (string) $status->PicNumber ?? NULL,
                    'status'                 => (string) $status->PackageStatusEventList->StatusEventList->StatusCode ?? NULL,
                    'status_date'            => (string) $status->PackageStatusEventList->StatusEventList->EventDateTime ?? NULL,
                    'status_description'     => (string) $status->PackageStatusEventList->StatusEventList->StatusDescription ?? NULL,
                ];
            }

            $data = [
                'responsestatus' => $responsestatus,
                'errorMessage'   => $errorMessage,
                'transaction_status'   => $statuses,
            ];

            return $data;

        }catch (Exception $e) {
            // Handle SOAP request errors
            if ($e instanceof RequestException && $e->hasResponse()) {
                Log::error('SOAP Error Response: ' . $e->getResponse()->getBody()->getContents());
            }
//            throw new Exception('Error creating label: ' . $e->getMessage());

            Log::info('Return Data Error: ' . json_encode($e->getMessage()));
        }

    }


    public function buildStatusRequestXML(array $transDetails)
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"/>');
        $body = $xml->addChild('soap:Body');
        $transactionlist = $body->addChild('StatusRequest', null,'www.envmgr.com/LabelService');
        $labelRequest = $transactionlist->addChild('PackageStatusRequest');

        $this->addSafeChild($labelRequest, 'RequesterID', $transDetails['requesterId'] ?? null);
        $this->addSafeChild($labelRequest, 'RequestID', $transDetails['requestId'] ?? null);
        $CertifiedIntermediary = $labelRequest->addChild('CertifiedIntermediary');

        $this->addSafeChild($CertifiedIntermediary, 'AccountID', $transDetails['accountId'] ?? null);
        $this->addSafeChild($CertifiedIntermediary, 'PassPhrase', $transDetails['passPhrase'] ?? null);

        $picNumbers = $labelRequest->addChild('PicNumbers');

        foreach($transDetails['transactions'] as $transaction){
            $this->addSafeChild($picNumbers, 'PicNumber', $transaction);
        }

        return $xml->asXML();
    }
}
