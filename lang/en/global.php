<?php

return [
    'module_name' => 'Analytics',
    'module_placeholder' => 'aAnalytics is installed. The dashboard arrives in a later release.',

    'permissions_group' => 'aAnalytics',
    'permission_view' => 'View analytics',
    'permission_security' => 'View security signals and actors',
    'permission_manage' => 'Manage analytics settings and security responses',

    'queue_worker_title' => 'aAnalytics jobs',
    'queue_worker_description' => 'Background jobs of aAnalytics: rollups, pruning and scoring.',
    'queue_unknown_job' => 'Unknown aAnalytics job ":job".',
    'queue_stask_missing' => 'The queue driver is set to sTask, but sTask is not installed.',
    'queue_system_missing' => 'The CMS task queue is not available.',

    'salt_created' => 'Salt for :day created; :deleted older salt(s) deleted, :sessions idle session(s) purged.',
    'salt_kept' => 'Salt for :day already exists; :deleted older salt(s) deleted, :sessions idle session(s) purged.',
    'salt_tables_missing' => 'The aAnalytics tables are missing. Run the migrations first.',
];
