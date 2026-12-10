<?php

/*
|--------------------------------------------------------------------------
| Business tools (docs/BUSINESS_TOOLS_PLAN.md, docs/BUSINESS_TOOLS_BUILD.md)
|--------------------------------------------------------------------------
|
| The tools a shop can use to run its business on iruali, each switched on per shop by an iruali admin
| (part 1): the feature list and summaries the Business tools page shows, the kinds of business with
| their words, starting units, expense categories and examples, and the general expense categories.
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
            'summary' => 'Items in kg, litres, pieces or any unit; every movement kept; stock counts; waste; low-stock alerts; iruali listings follow real stock.'],
        'buying' => ['name' => 'Buying', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Purchases from suppliers, what you owe, payments and due dates, supplier statements.'],
        'selling' => ['name' => 'Selling on invoice', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Invoices for sales outside the storefront, pay later, what customers owe, reminders, statements; iruali orders appear here by themselves.'],
        'money' => ['name' => 'Money and reports', 'addon' => false, 'billing' => 'monthly', 'price' => 0,
            'summary' => 'Cash and bank, expenses, profit, stock value, what I owe and am owed, GST when registered, export for an accountant.'],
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
    | starting units first in its unit lists, these expense categories added to the general ones (a
    | kind's own name wins, e.g. fishing's 'Boat repairs'), and these example items. Code and tables keep the
    | neutral names: trip, asset, output, member.
    */
    'kinds' => [
        'fishing' => [
            'name' => 'Fishing',
            'units' => ['kg', 'piece', 'box', 'tray', 'bag'],
            'words' => ['trip' => 'Trip', 'trips' => 'Trips', 'asset' => 'Boat', 'output' => 'Catch', 'members' => 'Crew', 'lead' => 'Captain', 'member' => 'Crew member'],
            'expenses' => ['fuel' => 'Fuel', 'ice' => 'Ice', 'bait' => 'Bait', 'food' => 'Food for the trip', 'repairs' => 'Boat repairs'],
            'examples' => ['Skipjack tuna (kg)', 'Yellowfin tuna (kg)', 'Reef fish (kg)', 'Frozen tuna loin (kg)'],
        ],
        'farming' => [
            'name' => 'Farming',
            'units' => ['kg', 'piece', 'bunch', 'bag', 'dozen'],
            'words' => ['trip' => 'Harvest', 'trips' => 'Harvests', 'asset' => 'Field', 'output' => 'Crop', 'members' => 'Workers', 'lead' => 'Lead', 'member' => 'Worker'],
            'expenses' => ['seed' => 'Seeds and seedlings', 'fertiliser' => 'Fertiliser', 'water' => 'Water', 'fuel' => 'Fuel', 'tools' => 'Tools'],
            'examples' => ['Chillies (kg)', 'Watermelon (piece)', 'Papaya (kg)', 'Cucumber (kg)'],
        ],
        'shop' => [
            'name' => 'Shop',
            'units' => ['piece', 'box', 'kg', 'litre', 'bag', 'dozen'],
            'words' => ['trip' => 'Job', 'trips' => 'Jobs', 'asset' => 'Place', 'output' => 'Output', 'members' => 'People', 'lead' => 'Lead', 'member' => 'Worker'],
            'expenses' => ['rent' => 'Rent', 'utilities' => 'Electricity and water'],
            'examples' => ['Rice 5 kg bag (piece)', 'Cooking oil (litre)'],
        ],
        'food' => [
            'name' => 'Food making',
            'units' => ['kg', 'g', 'piece', 'litre', 'tray', 'box'],
            'words' => ['trip' => 'Batch', 'trips' => 'Batches', 'asset' => 'Kitchen', 'output' => 'Output', 'members' => 'Team', 'lead' => 'Lead', 'member' => 'Team member'],
            'expenses' => ['ingredients' => 'Ingredients', 'packaging' => 'Packaging', 'gas' => 'Gas'],
            'examples' => ['Fish paste (kg)', 'Short eats (piece)'],
        ],
        'other' => [
            'name' => 'Other',
            'units' => ['piece', 'kg', 'litre', 'box'],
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
