<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | State Machines Path
    |--------------------------------------------------------------------------
    |
    | The path where your state machine YAML definitions are stored.
    | This is used by commands that manage YAML files (make, list, show, export, validate)
    | and the YAML loader. Can be an absolute path or relative to your Laravel base path.
    |
    */
    'state_machines_path' => database_path('state_machines'),

    /*
    |--------------------------------------------------------------------------
    | Generated Code Path
    |--------------------------------------------------------------------------
    |
    | The path where generated PHP classes (guards, actions, models) will be stored.
    | Used by the generate command.
    |
    */
    'generated_code_path' => app_path('StateMachines'),

    /*
    |--------------------------------------------------------------------------
    | Default State Field
    |--------------------------------------------------------------------------
    |
    | The default field name to use for storing state on your models.
    | This can be overridden in individual state machine definitions.
    |
    */
    'default_state_field' => 'state',

    /*
    |--------------------------------------------------------------------------
    | Transition Locking
    |--------------------------------------------------------------------------
    |
    | When enabled, a transition on a saved model runs in a database transaction
    | that locks the model's row (SELECT ... FOR UPDATE) and checks that its state
    | has not been changed by another request since the model was loaded. This
    | prevents two concurrent requests from running the same transition (and its
    | action) twice, or two different transitions from the same state.
    |
    */
    'lock_transitions' => true,

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    |
    | Enable or disable state machine events.
    |
    */
    'events' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | History Tracking
    |--------------------------------------------------------------------------
    |
    | Enable automatic tracking of state transitions.
    |
    */
    'history' => [
        'enabled' => false,
        'table' => 'state_machine_history',
    ],
];
