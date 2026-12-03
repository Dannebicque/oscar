<?php

namespace App\Poll;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Un refus à dire tel quel à la personne (F-79) : sa phrase devient le `title` de la réponse, en production aussi. */
final class PollProblem extends HttpException
{
}
