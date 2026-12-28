<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/storage.php';

if (!bizcore_r2_is_configured()) {
    fwrite(STDERR, "Set the R2 environment variables before running this integration check.\n");
    exit(2);
}
if (!class_exists(\GuzzleHttp\Client::class)) {
    fwrite(STDERR, "Run composer install before running the R2 integration check.\n");
    exit(2);
}

$key = 'healthchecks/bizcore-' . bin2hex(random_bytes(16)) . '.txt';
$payload = "BIZCORE Cloudflare R2 integration check\n";
$client = bizcore_r2_client();
$bucket = bizcore_r2_bucket();
$http = new \GuzzleHttp\Client(['timeout' => 30, 'connect_timeout' => 5]);
$uploaded = false;
$failure = null;

try {
    $putCommand = $client->getCommand('PutObject', [
        'Bucket' => $bucket,
        'Key' => $key,
        'ContentType' => 'text/plain',
    ]);
    $putRequest = $client->createPresignedRequest($putCommand, '+5 minutes');
    $uploaded = true;
    $putResponse = $http->request('PUT', (string) $putRequest->getUri(), [
        'headers' => ['Content-Type' => 'text/plain'],
        'body' => $payload,
    ]);
    if ($putResponse->getStatusCode() < 200 || $putResponse->getStatusCode() >= 300) {
        throw new RuntimeException('The presigned upload request did not succeed.');
    }
    $head = $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
    if ((int) ($head['ContentLength'] ?? -1) !== strlen($payload)) {
        throw new RuntimeException('The R2 object size did not match the test payload.');
    }
    $getCommand = $client->getCommand('GetObject', [
        'Bucket' => $bucket,
        'Key' => $key,
        'ResponseContentType' => 'text/plain',
    ]);
    $getRequest = $client->createPresignedRequest($getCommand, '+5 minutes');
    $getResponse = $http->request('GET', (string) $getRequest->getUri());
    if ((string) $getResponse->getBody() !== $payload) {
        throw new RuntimeException('The presigned download did not return the uploaded object contents.');
    }

    fwrite(STDOUT, "Cloudflare R2 presigned upload/download round-trip succeeded.\n");
} catch (Throwable $exception) {
    $failure = $exception->getMessage();
} finally {
    if ($uploaded) {
        try {
            $client->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
        } catch (Throwable $exception) {
            fwrite(STDERR, "Warning: the temporary integration object could not be removed.\n");
        }
    }
    if ($failure !== null) {
        fwrite(STDERR, 'Cloudflare R2 integration check failed: ' . $failure . PHP_EOL);
        exit(1);
    }
}
