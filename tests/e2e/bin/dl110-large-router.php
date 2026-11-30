<?php

declare(strict_types=1);

use App\Entity\SharedFile;
use App\Repository\DownloadDiagnosticEventRepository;
use App\Service\Download\EncryptedRangeReader;
use App\Service\Download\FileDownloadResource;
use App\Service\Download\RangeStreamResponder;
use App\Service\File\FileEncryptionService;
use App\Service\File\V2SegmentIndexService;
use App\Tests\Functional\Files\ProbeManagerRegistry;
use App\Tests\Unit\Service\Audit\CapturingDiagnosticLogger;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$cipher = (string) getenv('DL110_CIPHER');
$key = (string) getenv('DL110_KEY');
$size = (int) getenv('DL110_PLAIN_BYTES');
$log = (string) getenv('DL110_RANGE_LOG');
if ($cipher === '' || $key === '' || $size < 1) {
    http_response_code(500);
    echo 'dl110 router is not configured';
    return;
}

$encryption = new FileEncryptionService($key);
$reader = new EncryptedRangeReader($encryption, new V2SegmentIndexService($encryption));
$shared = new SharedFile(1, $cipher, 'private', 'dl110', 'hundred.bin', $size);
$logger = new CapturingDiagnosticLogger(new DownloadDiagnosticEventRepository(new ProbeManagerRegistry()), 'dl110');
$responder = new RangeStreamResponder($logger);
$response = $responder->respond(Request::createFromGlobals(), new FileDownloadResource($shared, $reader));
if ($log !== '') {
    file_put_contents($log, json_encode($logger->events, JSON_THROW_ON_ERROR));
}
$response->send();
