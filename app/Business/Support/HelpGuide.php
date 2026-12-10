<?php

namespace App\Business\Support;

use App\Services\Telegram\TelegramMenu;

/**
 * Seller Centre → Help → Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 13): each tool explained in
 * plain words, with worked examples in figures for a boat, a farm and a shop, and the Telegram buttons.
 * English here; the Dhivehi is in resources/lang/dv.json like every other string.
 */
class HelpGuide
{
    /** The page of each tool that "Open it" goes to */
    public const PAGES = [
        'people' => 'seller.business.people.index',
        'stock' => 'seller.business.items.index',
        'buying' => 'seller.business.purchases.index',
        'selling' => 'seller.business.invoices.index',
        'money' => 'seller.business.dashboard',
        'trips' => 'seller.business.trips.index',
        'processing' => 'seller.business.batches.index',
        'staff' => 'seller.business.workers.index',
        'connections' => 'seller.business.connections.index',
    ];

    /**
     * Each tool: its title, the short summary on the help's first page, what it is, how to use it, the
     * worked examples and what else is good to know.
     *
     * @return array<string, array{title: string, summary: string, intro: string, how: list<string>, examples: list<string>, notes: list<string>}>
     */
    public static function tools(): array
    {
        return [
            'people' => [
                'title' => __('People and the books'),
                'summary' => __('Add your suppliers, customers and workers once. Everything you buy, sell, pay or receive is written in the books for you; a person\'s statement shows what they owe or are owed.'),
                'intro' => __('Everyone you buy from, sell to or pay: suppliers, customers and workers. Each person\'s page shows, from your books, what they owe you or what you owe them.'),
                'how' => [
                    __('Add a person once, with their phone number, and tick supplier, customer or worker. One person can be more than one.'),
                    __('Give a customer payment terms (for example 30 days) and, if you want, a credit limit.'),
                    __('Open a person to see their statement for any dates: every purchase, sale and payment with the balance after it. Print it or send its link.'),
                    __('Starting while people already owe you, or you owe them? The owner or a manager enters an opening balance on their page.'),
                    __('Books: the owner can close the books through a day. Nothing on or before it can be added, changed or undone after that.'),
                ],
                'examples' => [
                    __('A boat: on the first day the ice plant is owed 1,200.00 and Resort Kitchen owes 3,500.00. Enter both as opening balances: Resort Kitchen\'s statement starts at 3,500.00.'),
                    __('A farm: a shop in Malé buys on 14-day terms with a credit limit of 5,000.00. It owes 4,200.00, so an invoice of 1,400.00 (5,600.00 in all) needs the owner\'s or a manager\'s yes.'),
                    __('A shop: a café owes 850.00 at the end of March. Send its statement by link: the café sees each order and payment, and 850.00 at the end.'),
                ],
                'notes' => [
                    __('Staff see the people their work needs: a buyer sees suppliers, sales staff see customers.'),
                ],
            ],
            'stock' => [
                'title' => __('Stock'),
                'summary' => __('Each item in its own unit (kg, litre, piece, bunch). Every movement is kept. Count what is really there from time to time: only the differences change your stock.'),
                'intro' => __('Each item in its own unit (kg, litre, piece, bunch...). Every movement in and out is kept with its cost, so the stock page shows how much you have and what it is worth.'),
                'how' => [
                    __('Add an item with its unit and, for an alert when it runs low, a reorder level.'),
                    __('Enter the opening stock once: how much you have today and what it cost.'),
                    __('Purchases add stock and invoices take it out by themselves. Use Adjust for anything else (with a reason) and Waste for what spoiled.'),
                    __('Count from time to time: start a count, enter what is really there, check the differences, then Post the count. Only the differences change your stock.'),
                    __('Link an item to your listings on iruali: a linked listing shows as many as this stock allows, and online orders take from it.'),
                ],
                'examples' => [
                    __('A boat: 500 kg of ice at 1.50 a kg is worth 750.00. Friday\'s count finds 460 kg: Post the count and 40 kg (60.00) goes to stock gain or loss.'),
                    __('A farm: 20 bags of fertiliser at 180.00 are worth 3,600.00. 2 bags got wet: enter them as Waste and you have 18 bags worth 3,240.00.'),
                    __('A shop: 10 bags of rice at 400.00 and later 10 bags at 440.00. The average cost is 420.00 a bag, and each bag sold costs 420.00.'),
                ],
                'notes' => [
                    __('A mistake? Undo an opening, an adjustment or a waste on the item\'s page, and Undo this count on a posted count: the stock and the books go back. If some of it has gone out since at another cost, the difference is booked as a stock gain or loss.'),
                    __('Selling before you enter what you bought? The owner can let stock go below zero; when it comes back above zero its value is corrected.'),
                    __('On Telegram, Stock shows this stock; Listing stock changes the stock of a listing that is not linked to an item.'),
                ],
            ],
            'buying' => [
                'title' => __('Buying'),
                'summary' => __('Enter a purchase with the price you paid this time. Pay now or owe it; pay a supplier later in parts. "What I owe" lists every supplier, the late ones first.'),
                'intro' => __('A purchase is what you bought from a supplier: the items, how much, and the price you paid this time. Saving it adds the stock at that price and writes what you owe.'),
                'how' => [
                    __('New purchase: pick the supplier and the day, add the lines (item, quantity, price), and say whether you paid now or owe it, with a due date.'),
                    __('Not sure yet? Save as a draft. Nothing is in your stock or books until you open the draft and save the purchase.'),
                    __('Pay a supplier later, all at once or in parts. One payment can pay several purchases, the oldest first; paying more than you owe leaves a credit with them.'),
                    __('"What I owe" lists every supplier with how much and how late, the latest first.'),
                    __('A wrong purchase? Void this purchase: its stock goes back out at the cost it came in at, and the debt is cleared.'),
                ],
                'examples' => [
                    __('A boat: 2,000 kg of ice at 1.50 a kg from the ice plant, owed: 3,000.00. Pay 1,000.00 on the 10th and 2,000.00 on the 30th, and the ice plant is off "What I owe".'),
                    __('A farm: seeds for 450.00 paid in cash, and 10 bags of fertiliser at 180.00 owed: you owe the seller 1,800.00.'),
                    __('A shop: a wholesaler\'s bill of 1,000.00 plus 8% GST (80.00) is 1,080.00, paid by transfer. A GST-registered shop\'s 80.00 goes to GST on purchases.'),
                ],
                'notes' => [
                    __('Buying staff see purchases, suppliers and what you owe; only they, a manager and the owner can enter purchases.'),
                ],
            ],
            'selling' => [
                'title' => __('Selling on invoice'),
                'summary' => __('An invoice for sales outside the storefront: print it or send the link. Remind customers who are late by SMS (once a week at most) or WhatsApp.'),
                'intro' => __('An invoice for a sale outside the storefront: the customer (or a cash sale), the lines and the price. Saving it takes the stock out at its average cost and writes what the customer owes, so each invoice shows its profit.'),
                'how' => [
                    __('New invoice: pick the customer, add the lines, and say whether it is paid now or due later; the customer\'s payment terms fill the due date.'),
                    __('Not ready to send? Save as a draft. Nothing is in your stock or books until you save the invoice.'),
                    __('Print the invoice or send its link: the customer opens it without an account.'),
                    __('Getting paid: record a payment against one or several invoices, the oldest first. "Who owes me" lists every customer with how late.'),
                    __('Remind a late customer by SMS (at most once a week each) or on WhatsApp.'),
                    __('A wrong invoice? Void this invoice: its stock comes back at the cost it left at.'),
                ],
                'examples' => [
                    __('A boat: 40 kg of loins at 95.00 a kg to a resort is 3,800.00, due in 30 days. The loins cost 60.00 a kg (2,400.00), so the invoice\'s profit is 1,400.00.'),
                    __('A farm: 300 kg of watermelon at 12.00 a kg to a shop in Malé is 3,600.00. It pays 1,800.00 now and owes 1,800.00.'),
                    __('A shop: a café\'s weekly orders of 250.00, 310.00 and 290.00 on account. One statement at the end of the month shows 850.00 to pay.'),
                ],
                'notes' => [
                    __('Online sales: when an order for a listing linked to an item is paid, it shows here as an online sale that cannot be edited. The customer is "iruali (online sales)"; iruali\'s commission is an expense, and the rest is owed by iruali until your payout.'),
                    __('The payout clears it by itself: iruali\'s fees taken from it are an expense, a refund taken from it comes off your sales, and the bank gets what the payout paid. A payment from iruali is never entered by hand.'),
                    __('A customer over their credit limit needs the owner\'s or a manager\'s yes.'),
                ],
            ],
            'money' => [
                'title' => __('Money and reports'),
                'summary' => __('Expenses with a photo of the receipt, cash and bank, money moved between them. Profit, what you own and owe, and an export for your accountant, for any period.'),
                'intro' => __('Your cash and bank, the expenses you pay, and the reports, all from the same books.'),
                'how' => [
                    __('Expense: what it was for (fuel, rent, electricity...), the amount, the day, and paid from cash or bank or owed to someone. Add a photo of the receipt: only your shop\'s people can open it.'),
                    __('Move money between cash and bank. The owner records money they put in or take out.'),
                    __('Reports for any dates: profit, what you own and owe, money in and out, GST (for a registered shop) and everything for your accountant. Each prints and downloads as CSV.'),
                    __('A wrong expense or payment? Undo it: the books go back.'),
                ],
                'examples' => [
                    __('A boat: fuel 2,400.00 and food 600.00 this month, paid in cash with photos of the receipts. The catch sold for 9,000.00, so this month\'s profit is 6,000.00.'),
                    __('A farm: water 150.00 and transport 400.00 paid from the bank. 2,000.00 of cash taken to the bank is moved from cash to bank: the total stays the same.'),
                    __('A shop: rent 8,000.00 and electricity 1,200.00. Sales of 30,000.00, less goods that cost 18,000.00, less those 9,200.00, leave a profit of 2,800.00.'),
                ],
                'notes' => [
                    __('The money page shows cash and bank, who owes you, what you owe, the stock value and this month\'s profit.'),
                ],
            ],
            'trips' => [
                'title' => __('Trips and shares'),
                'summary' => __('A boat: who went, the fuel and ice, the catch at this trip\'s price. Settling shares the profit by units (the boat takes its shares too). A farm does the same with a harvest.'),
                'intro' => __('A trip (a harvest on a farm, a job elsewhere) keeps who went, what it cost and what came back, then shares the profit by share units. The pages use your kind of business\'s words.'),
                'how' => [
                    __('New trip: pick the boat (or field) and who went. Share units come from its usual plan and can be changed for this trip; the boat takes shares too.'),
                    __('Add the trip\'s expenses (fuel, ice, food) and what came back at this trip\'s price: into your own stock, or sold to someone (an invoice).'),
                    __('A wrong line while the trip is open? Remove it: its stock goes back out, or its invoice is voided. A wrong expense is undone.'),
                    __('Settle (the owner): income less expenses is the profit. An owner\'s cut, if set, comes off first; the rest is divided by units. Workers\' shares are owed to them until paid; the boat\'s share stays yours.'),
                    __('Settled with a mistake? Undo settlement, correct it and settle again. Shares already paid must be undone first.'),
                    __('A trip that loses money: the owner carries the loss, or it is carried into the boat\'s next trip as an expense.'),
                ],
                'examples' => [
                    __('A boat: the boat takes 2 shares, the captain 2 and each of two crew 1, so 6 units. Catch 9,000.00 less fuel and ice 3,000.00 is a profit of 6,000.00, 1,000.00 a unit: the boat 2,000.00, the captain 2,000.00, each crew member 1,000.00.'),
                    __('A farm: a harvest shared between the field (2 units) and 8 pickers (1 each). 1,200 kg of chillies at 20.00 is 24,000.00; less 4,000.00 of costs, 20,000.00 is shared at 2,000.00 a unit: the field 4,000.00, each picker 2,000.00.'),
                    __('A shop: a catering job brings in 5,000.00 and costs 2,000.00. The 3,000.00 is shared by three people with 1 unit each: 1,000.00 each.'),
                ],
                'notes' => [
                    __('With an owner\'s cut of 10% on a profit of 6,000.00, 600.00 comes off first and 5,400.00 is shared.'),
                    __('The settlement sheet prints and can be shared with the crew by its link.'),
                ],
            ],
            'processing' => [
                'title' => __('Processing'),
                'summary' => __('Whole fish in, loins and flakes out: the cost is spread over what came out, and the page shows the yield.'),
                'intro' => __('Turn what you have into something else: whole fish into loins, chillies into powder. A batch takes items out of stock and puts the new ones in, with the cost carried over.'),
                'how' => [
                    __('New batch: what went in (item and quantity), what came out, and any waste.'),
                    __('The cost of what went in is spread over what came out by weight, or by the share you set for each output. Waste carries no cost.'),
                    __('The page shows the yield: the weight out over the weight in.'),
                    __('A wrong batch? Undo this batch: what came out goes back out, and what went in comes back.'),
                ],
                'examples' => [
                    __('A boat: 100 kg of tuna that cost 3,000.00 gives 55 kg of loins, 15 kg of flakes and 30 kg of waste. By weight the 3,000.00 is spread over 70 kg: loins 2,357.14, flakes 642.86. Yield 70%.'),
                    __('A farm: 50 kg of fresh chillies that cost 1,000.00 dried into 8 kg of chilli powder: each kg of powder costs 125.00. Yield 16%.'),
                    __('A shop: a 25 kg bag of rice that cost 450.00 packed into 25 packs of 1 kg: each pack costs 18.00.'),
                ],
                'notes' => [],
            ],
            'staff' => [
                'title' => __('Workers and pay'),
                'summary' => __('Wages, advances, bonuses and deductions for each worker, what you pay them, and each worker\'s own statement.'),
                'intro' => __('What each worker earns, is advanced and is paid, with their own statement: wages, shares from trips, advances, bonuses, deductions and payments.'),
                'how' => [
                    __('Wages due: the amount for a period (for example March). It is owed to the worker until you pay it.'),
                    __('A bonus or a deduction is added to, or taken from, what is owed.'),
                    __('Pay wages from cash or bank, all or part. An advance is paid before anything is due: the worker owes it back from the next wages.'),
                    __('Each worker\'s page lists everything with the balance after each line. A wrong line? Undo it there: the books go back.'),
                    __('A worker who connects their own iruali account sees what they are owed in My Account.'),
                ],
                'examples' => [
                    __('A boat: a crew member gets an advance of 1,500.00 before the season. March wages are 4,000.00, so 2,500.00 is left to pay.'),
                    __('A farm: pickers earn 250.00 a day. 4 days is 1,000.00 of wages due, paid each Thursday.'),
                    __('A shop: monthly wages of 6,000.00, an Eid bonus of 1,000.00 and a deduction of 300.00 for a broken scale: 6,700.00 to pay.'),
                ],
                'notes' => [
                    __('The workers page lists what is owed to every worker, wages and shares.'),
                ],
            ],
            'connections' => [
                'title' => __('Trade connections'),
                'summary' => __('Link your books with the businesses you trade with on iruali: what one of you enters, the other only confirms.'),
                'intro' => __('Link your books with another business on iruali, so what one of you enters the other only confirms. Free.'),
                'how' => [
                    __('Invite a supplier or customer from their page, by a link or their phone number. They accept when signed in.'),
                    __('An invoice you save for a linked customer arrives in their inbox as a bill. When they confirm it, it becomes their purchase; your items are matched to theirs once and remembered.'),
                    __('A payment one side records asks the other to confirm it.'),
                    __('Something wrong? Mark it Questioned and a message thread opens on it.'),
                    __('Each side\'s page shows both balances, by your records and by theirs, and what differs. Ending a link keeps each side\'s own records.'),
                ],
                'examples' => [
                    __('A boat linked to the resort it supplies: your invoice for 3,800.00 arrives as their bill. They confirm it, and both of you show 3,800.00 owed.'),
                    __('A farm linked to the shop that buys its crop: the shop records a payment of 1,800.00, you confirm it, and both balances go down by 1,800.00.'),
                    __('A shop linked to its wholesaler: a bill of 1,080.00 arrives with one wrong line. The shop marks it Questioned and the wholesaler corrects it.'),
                ],
                'notes' => [],
            ],
        ];
    }

    /**
     * Every Business tools button in a shop's Telegram chat (TelegramMenu), in the words it shows, with what
     * it does; the trip buttons in the shop's kind of business's words.
     *
     * @return list<array{label: string, does: string}>
     */
    public static function telegram(string $kind): array
    {
        $does = [
            '/items' => __('Your Business tools stock: the lowest items first, or find one by name.'),
            '/stock' => __('Change the stock of a listing that is not linked to an item.'),
            '/owe' => __('What you owe each supplier, the latest first.'),
            '/owed' => __('Who owes you, the latest first.'),
            '/business' => __('Today in money: sales, money in and out, and what is due this week.'),
            '/bought' => __('Enter a purchase.'),
            '/sold' => __('Enter an invoice.'),
            '/paid' => __('Pay a supplier.'),
            '/gotpaid' => __('Record what a customer paid you.'),
            '/expense' => __('Enter an expense, with a photo of the receipt if you like.'),
            '/count' => __('Count one item: its stock is set to what you counted.'),
            '/paidworker' => __('Pay a worker their wages or an advance.'),
            '/processed' => __('Enter a processing batch: what went in and what came out.'),
            '/trips' => __('The open trips with their figures so far.'),
            '/newtrip' => __('Start a trip: the boat and who went.'),
            '/tripexpense' => __('Add an expense to an open trip.'),
            '/catch' => __('Add what came back from a trip.'),
            '/settle' => __('Settle a trip after seeing its figures (the owner).'),
        ];
        $buttons = [];
        foreach (TelegramMenu::BUSINESS_STOCK + TelegramMenu::BUSINESS + TelegramMenu::tripButtons($kind) as $label => $command) {
            $buttons[] = ['label' => $label, 'does' => $does[$command] ?? ''];
        }

        return $buttons;
    }
}
