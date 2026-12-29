<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Tests\Fixtures;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Answers in "before", so CodeIgniter never runs the "after" filters.
 */
class AnsweringFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return service('response')->setStatusCode(429)->setBody('slow down');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
