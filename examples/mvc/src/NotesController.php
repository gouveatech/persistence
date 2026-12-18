<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Examples\Mvc;

use GouveaTech\Mvc\Controller\ControllerResponder;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class NotesController
{
    public function __construct(
        private readonly ConnectionRegistry $connections,
        private readonly ControllerResponder $responses,
    ) {
    }

    /** @param array<string, string> $parameters */
    public function index(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $notes = $this->connections->connection()->table('notes')->orderBy('id')->get();

        return $this->responses->view('notes', ['notes' => $notes]);
    }
}
