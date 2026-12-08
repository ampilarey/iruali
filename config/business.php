<?php

/*
|--------------------------------------------------------------------------
| Business tools (docs/BUSINESS_TOOLS_PLAN.md, docs/BUSINESS_TOOLS_BUILD.md)
|--------------------------------------------------------------------------
|
| The tools a shop can use to run its business on iruali, each switched on per shop by an iruali admin
| (part 1). Nothing reads this file yet except the tests: it is the agreed list the parts build on.
|
*/

return [

    /*
    | The features an admin can switch on for a shop, in the order the Seller Centre shows them.
    | `addon`: an industry add-on rather than a general tool. `price` and `billing`: what a new shop's
    | feature starts at in the admin form (MVR; the admin sets each shop's own price). `people` has no
    | price: it is readable whenever any other feature is.
    */
    'features' => [
        'people' => ['name' => 'People and businesses', 'addon' => false, 'billing' => null, 'price' => 0,
            'summary' => 'Suppliers, customers and workers in one list, with what each owes or is owed.'],
        'stock' => ['name' => 'Stock', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Items in kg, litres, pieces or any unit; every movement kept; stock counts; waste; low-stock alerts.'],
        'buying' => ['name' => 'Buying', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Purchases from suppliers, what you owe, payments and due dates, supplier statements.'],
        'selling' => ['name' => 'Selling on invoice', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Invoices for sales outside the storefront, pay later, what customers owe, reminders, statements.'],
        'money' => ['name' => 'Money and reports', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Cash and bank, expenses, profit, what you own and owe, GST when registered, export for an accountant.'],
        'staff' => ['name' => 'Workers and pay', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Workers, wages, advances, and what each worker is owed and has been paid.'],
        'processing' => ['name' => 'Processing', 'addon' => true, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Turning one item into others, with the weight lost and the cost carried over.'],
        'trips' => ['name' => 'Trips and shares', 'addon' => true, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'A boat trip or a harvest: who took part, expenses, what came back, profit, and each share.'],
        'connections' => ['name' => 'Trade connections', 'addon' => true, 'billing' => null, 'price' => 0,
            'summary' => 'Link a supplier or customer to their own iruali account: invoices arrive as bills to confirm, one balance for both.'],
    ],

    // Days a charge may stay unpaid before its feature turns read-only (part 1)
    'grace_days' => 14,

    // Units every shop starts with; a shop can add its own (part 3)
    'units' => ['kg', 'g', 'litre', 'piece', 'box', 'bunch', 'bag', 'dozen', 'tray'],

    /*
    | Kinds of business. A shop picks one once (part 2) and gets these words on its pages, these
    | expense categories added to the general ones, and these example items. Code and tables keep the
    | neutral names: trip, asset, output, member.
    */
    'kinds' => [
        'fishing' => [
            'name' => 'Fishing',
            'words' => ['trip' => 'Trip', 'trips' => 'Trips', 'asset' => 'Boat', 'output' => 'Catch', 'members' => 'Crew', 'lead' => 'Captain', 'member' => 'Crew member'],
            'expenses' => ['fuel' => 'Fuel', 'ice' => 'Ice', 'bait' => 'Bait', 'food' => 'Food for the trip', 'repairs' => 'Boat repairs'],
            'examples' => ['Skipjack tuna (kg)', 'Yellowfin tuna (kg)', 'Reef fish (kg)', 'Frozen tuna loin (kg)'],
        ],
        'farming' => [
            'name' => 'Farming',
            'words' => ['trip' => 'Harvest', 'trips' => 'Harvests', 'asset' => 'Field', 'output' => 'Crop', 'members' => 'Workers', 'lead' => 'Lead', 'member' => 'Worker'],
            'expenses' => ['seed' => 'Seeds and seedlings', 'fertiliser' => 'Fertiliser', 'water' => 'Water', 'fuel' => 'Fuel', 'tools' => 'Tools'],
            'examples' => ['Chillies (kg)', 'Watermelon (piece)', 'Papaya (kg)', 'Cucumber (kg)'],
        ],
        'shop' => [
            'name' => 'Shop',
            'words' => ['trip' => 'Job', 'trips' => 'Jobs', 'asset' => 'Place', 'output' => 'Output', 'members' => 'People', 'lead' => 'Lead', 'member' => 'Worker'],
            'expenses' => ['rent' => 'Rent', 'utilities' => 'Electricity and water'],
            'examples' => ['Rice 5 kg bag (piece)', 'Cooking oil (litre)'],
        ],
        'food' => [
            'name' => 'Food making',
            'words' => ['trip' => 'Batch', 'trips' => 'Batches', 'asset' => 'Kitchen', 'output' => 'Output', 'members' => 'Team', 'lead' => 'Lead', 'member' => 'Team member'],
            'expenses' => ['ingredients' => 'Ingredients', 'packaging' => 'Packaging', 'gas' => 'Gas'],
            'examples' => ['Fish paste (kg)', 'Short eats (piece)'],
        ],
        'other' => [
            'name' => 'Other',
            'words' => ['trip' => 'Job', 'trips' => 'Jobs', 'asset' => 'Asset', 'output' => 'Output', 'members' => 'People', 'lead' => 'Lead', 'member' => 'Worker'],
            'expenses' => [],
            'examples' => [],
        ],
    ],

    // Expense categories every shop has (part 2 makes one expense account for each)
    'expense_categories' => [
        'wages' => 'Wages', 'rent' => 'Rent', 'utilities' => 'Electricity and water', 'transport' => 'Transport and freight',
        'fuel' => 'Fuel', 'repairs' => 'Repairs and maintenance', 'phone' => 'Phone and internet', 'fees' => 'Bank and card fees',
        'iruali' => 'iruali fees', 'other' => 'Other',
    ],

];
