<?php

declare(strict_types=1);

namespace App\Service\Task;

use App\Entity\Mail\Account;
use App\Entity\Task\TaskList;

/** One shared mailbox's task list as one member sees it (#1023). */
final readonly class SharedTaskList
{
    public function __construct(
        public TaskList $list,
        public Account  $mailbox,
        public bool     $editable,
    ) {
    }
}
