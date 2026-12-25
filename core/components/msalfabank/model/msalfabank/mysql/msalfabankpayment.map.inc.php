<?php

$xpdo_meta_map['msAlfaBankPayment'] = [
    'package' => 'msalfabank',
    'version' => '1.1',
    'table' => 'msalfabank_payments',
    'extends' => 'xPDOSimpleObject',
    'tableMeta' => [
        'engine' => 'InnoDB',
    ],
    'fields' => [
        'order_id' => 0,
        'md_order' => '',
        'order_number' => '',
        'amount' => 0,
        'refunded_amount' => 0,
        'form_url' => '',
        'status' => 'registered',
        'settled' => '',
        'created_at' => null,
        'updated_at' => null,
    ],
    'fieldMeta' => [
        'order_id' => [
            'dbtype' => 'int',
            'precision' => '10',
            'attributes' => 'unsigned',
            'phptype' => 'integer',
            'null' => false,
            'default' => 0,
        ],
        'md_order' => [
            'dbtype' => 'varchar',
            'precision' => '36',
            'phptype' => 'string',
            'null' => false,
            'default' => '',
        ],
        'order_number' => [
            'dbtype' => 'varchar',
            'precision' => '36',
            'phptype' => 'string',
            'null' => false,
            'default' => '',
        ],
        'amount' => [
            'dbtype' => 'int',
            'precision' => '10',
            'attributes' => 'unsigned',
            'phptype' => 'integer',
            'null' => false,
            'default' => 0,
        ],
        'refunded_amount' => [
            'dbtype' => 'int',
            'precision' => '10',
            'attributes' => 'unsigned',
            'phptype' => 'integer',
            'null' => false,
            'default' => 0,
        ],
        'form_url' => [
            'dbtype' => 'varchar',
            'precision' => '512',
            'phptype' => 'string',
            'null' => false,
            'default' => '',
        ],
        'status' => [
            'dbtype' => 'varchar',
            'precision' => '20',
            'phptype' => 'string',
            'null' => false,
            'default' => 'registered',
        ],
        'settled' => [
            'dbtype' => 'varchar',
            'precision' => '20',
            'phptype' => 'string',
            'null' => false,
            'default' => '',
        ],
        'created_at' => [
            'dbtype' => 'datetime',
            'phptype' => 'datetime',
            'null' => true,
        ],
        'updated_at' => [
            'dbtype' => 'datetime',
            'phptype' => 'datetime',
            'null' => true,
        ],
    ],
    'indexes' => [
        'order_id' => [
            'alias' => 'order_id',
            'primary' => false,
            'unique' => false,
            'type' => 'BTREE',
            'columns' => [
                'order_id' => ['length' => '', 'collation' => 'A', 'null' => false],
            ],
        ],
        'md_order' => [
            'alias' => 'md_order',
            'primary' => false,
            'unique' => true,
            'type' => 'BTREE',
            'columns' => [
                'md_order' => ['length' => '', 'collation' => 'A', 'null' => false],
            ],
        ],
        'order_number' => [
            'alias' => 'order_number',
            'primary' => false,
            'unique' => true,
            'type' => 'BTREE',
            'columns' => [
                'order_number' => ['length' => '', 'collation' => 'A', 'null' => false],
            ],
        ],
    ],
    'aggregates' => [
        'Order' => [
            'class' => 'msOrder',
            'local' => 'order_id',
            'foreign' => 'id',
            'cardinality' => 'one',
            'owner' => 'foreign',
        ],
    ],
];
