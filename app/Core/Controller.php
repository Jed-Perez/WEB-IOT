<?php
declare(strict_types=1);

namespace App\Core;

abstract class Controller extends \App\Controllers\BaseController
{
    protected function render(string $view, array $data = [], string $layout = 'auth'): void
    {
        $data['content'] = view($view, $data);
        echo view('layouts/' . $layout, $data);
    }

}
