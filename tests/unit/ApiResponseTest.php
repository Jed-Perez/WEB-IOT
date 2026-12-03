<?php

use App\Core\ApiController;
use CodeIgniter\HTTP\Response;
use CodeIgniter\Test\CIUnitTestCase;

final class ApiResponseTest extends CIUnitTestCase
{
    public function testJsonSetsTheFrameworkStatusAndHeaders(): void
    {
        $controller = new class extends ApiController {
            public function emitPayload(int $status): Response
            {
                $this->response = new Response(config('App'));
                $this->json(['id' => 42], $status);
                return $this->response;
            }
        };
        foreach ([200, 201] as $status) {
            ob_start();
            try {
                $response = $controller->emitPayload($status);
                $body = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $this->assertSame($status, $response->getStatusCode());
            $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
            $this->assertContains('no-store', array_map('trim', explode(',', $response->getHeaderLine('Cache-Control'))));
            $this->assertSame(['id' => 42], json_decode($body, true));
        }
    }
}
