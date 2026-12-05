<?php

return [
    'role' => [
        'employee' => 'Employee',
        'supervisor' => 'Supervisor',
        'admin' => 'Administrator',
    ],
    'role_description' => [
        'employee' => 'Sees their own onboarding plan and the tasks assigned to them, completes their tasks and confirms completions.',
        'supervisor' => 'Also manages templates, creates onboarding plans and follows and edits the plans they supervise.',
        'admin' => 'Also sees every plan, manages users and settings, and exports and permanently deletes personal data.',
    ],
    'kind' => [
        'task' => 'Task',
        'training' => 'Training',
        'session' => 'Orientation session',
    ],
    'responsible' => [
        'employee' => 'The new employee',
        'supervisor' => 'The supervisor',
        'user' => 'A specific person',
    ],
    'plan_status' => [
        'active' => 'In progress',
        'completed' => 'Completed',
        'archived' => 'Archived',
    ],
    'task_status' => [
        'overdue' => 'Overdue',
        'due_soon' => 'Due soon',
        'open' => 'Open',
        'awaiting_confirmation' => 'Awaiting confirmation',
        'done' => 'Done',
    ],
];
