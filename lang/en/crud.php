<?php

declare(strict_types=1);

return [
    'view'            => 'View',
    'create'          => 'Create',
    'edit'            => 'Edit',
    'update'          => 'Update',
    'delete'          => 'Delete',
    'restore'         => 'Restore',
    'forceDelete'     => 'Permanently delete',
    'cancel'          => 'Cancel',
    'success'         => 'Success',
    'failed'          => 'Operation failed',
    'failed_operate'  => 'Failed to :operation :subject.',
    'failure_message' => 'The :resource could not be changed. Refresh the list before trying again.',
    'details'         => ':Resource details',
    'empty_fields'    => 'No display fields selected.',
    'trash'           => 'Trash',
    'trashed'         => 'Trashed',
    'confirm'         => [
        'delete'      => 'Delete :resource?',
        'forceDelete' => 'Permanently delete :resource?',
    ],
    'warning' => [
        'delete'      => 'Confirm deletion of this :resource.',
        'forceDelete' => 'This permanently removes the :resource and cannot be undone.',
    ],
    'completed' => [
        'delete'      => ':Resource deleted.',
        'restore'     => ':Resource restored.',
        'forceDelete' => ':Resource permanently deleted.',
    ],
    'pages' => [
        'index'  => ':Resource - Index',
        'show'   => ':Resource - Details',
        'create' => 'Create :resource',
        'edit'   => 'Edit :resource',
    ],
];
