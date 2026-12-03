<?php
declare(strict_types=1);

namespace App\Core;

use CodeIgniter\Debug\ExceptionHandler;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\Exceptions\HTTPExceptionInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Exceptions;
use Throwable;

final class GreenPulseExceptionHandler implements ExceptionHandlerInterface
{
    public function __construct(private readonly Exceptions $config)
    {
    }

    public function handle(
        Throwable $exception,
        RequestInterface $request,
        ResponseInterface $response,
        int $statusCode,
        int $exitCode,
    ): void {
        if ($request instanceof IncomingRequest && str_starts_with($request->getUri()->getPath(), '/api/')) {
            $status = $exception instanceof HttpException
                ? $exception->status
                : ($exception instanceof HTTPExceptionInterface && $exception->getCode() >= 400 && $exception->getCode() < 600
                    ? $exception->getCode()
                    : 500);
            $message = $status === 500
                ? 'The service is unavailable. Check the database setup and server logs.'
                : $exception->getMessage();

            if ($status === 500) {
                log_message('error', (string) $exception);
            }

            $response->setStatusCode($status);
            $response->setHeader('Content-Type', 'application/json; charset=utf-8');
            $response->setHeader('Cache-Control', 'no-store');
            $response->setBody(json_encode(['error' => $message], JSON_THROW_ON_ERROR));
            $response->send();

            if (ENVIRONMENT !== 'testing') {
                exit($exitCode);
            }

            return;
        }

        (new ExceptionHandler($this->config))->handle($exception, $request, $response, $statusCode, $exitCode);
    }
}
