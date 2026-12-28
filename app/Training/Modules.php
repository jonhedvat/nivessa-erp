<?php

namespace App\Training;

/**
 * Interactive staff training (/training). Each module is a list of short steps:
 *   lesson - text to read ('title', 'html')
 *   choice - pick one ('q', 'options', 'answer' = index of the right one, 'why')
 *   order  - tap the steps in order ('q', 'items' written in the RIGHT order, 'why')
 *   sort   - put each item in one of two groups ('q', 'buckets', 'items' = [text, bucket], 'why')
 *
 * To change a lesson or question, edit it here. Keep the slug the same, because
 * finished modules are saved by slug. Facts come from App\Help\Catalog; if a
 * rule changes there, change it here too.
 */
class Modules
{
    const TRACKS = [
        'everyone' => ['Start here', 'Everyone does these first.'],
        'register' => ['Running the register', 'For anyone who rings up customers.'],
        'product'  => ['Buying, pricing and listing', 'For anyone who buys, prices or puts out product.'],
        'orders'   => ['Phones and shipping', 'For anyone who answers customers or packs orders.'],
        'lead'     => ['Store leads', 'For store leads and managers.'],
    ];

    public static function find($slug)
    {
        foreach (self::all() as $m) {
            if ($m['slug'] === $slug) {
                return $m;
            }
        }

        return null;
    }

    /** Position of every question in a module: [step index => step]. */
    public static function questions(array $module)
    {
        return array_filter($module['steps'], function ($s) {
            return $s['type'] !== 'lesson';
        });
    }

    /** Was this answer right? */
    public static function isCorrect(array $step, $given)
    {
        if ($step['type'] === 'choice') {
            return is_numeric($given) && (int) $given === $step['answer'];
        }
        if (!is_array($given)) {
            return false;
        }
        $given = array_map('intval', array_values($given));
        if ($step['type'] === 'order') {
            return $given === range(0, count($step['items']) - 1);
        }

        return $given === array_column($step['items'], 1);
    }

    public static function all()
    {
        return [
            // ---------------------------------------------------- everyone
            [
                'slug' => 'welcome', 'track' => 'everyone', 'minutes' => 4,
                'title' => 'Welcome to Nivessa',
                'summary' => 'Who we are, how we treat people, and who to ask for help.',
                'guides' => ['getting-started', 'sales-training'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'What we are here to do', 'html' => '<p>Nivessa brings people together through music. The stores are a place to dig, listen, talk about records and feel at home.</p><p>We are <strong>not record snobs</strong>. We welcome everyone, from lifelong collectors to someone buying their first record.</p><p class="tr-key">Be knowledgeable. Be helpful. Be kind.</p>'],
                    ['type' => 'choice', 'q' => 'Someone says, "Sorry, this is probably a dumb question. I just got my first turntable and I don\'t know what to buy." What is the best reply?', 'options' => ['"Welcome! What music do you love? Let\'s find you a great first record."', '"You should probably learn about pressings first."', '"The beginner stuff is over there."'], 'answer' => 0, 'why' => 'Nobody needs to know anything about records to shop with us. Ask what they love and help them find it.'],
                    ['type' => 'lesson', 'title' => 'How we work together', 'html' => '<ul><li><strong>Top customer service.</strong> The customer in front of you always comes first.</li><li><strong>Efficiency.</strong> Work smarter, stay focused and use quiet time well.</li><li><strong>Speed.</strong> When someone asks for something, get right to it.</li><li><strong>Calm.</strong> The stores get busy and plans change. Keep your cool.</li><li><strong>Respect.</strong> No egos, no gossip and no politics at work.</li><li><strong>Ideas.</strong> If you see a better way to do something, tell us.</li></ul>'],
                    ['type' => 'choice', 'q' => 'You are frustrated with how a coworker leaves the front desk. What should you do?', 'options' => ['Tell the other cashiers about it', 'Take it directly to your manager', 'Post about it in Slack'], 'answer' => 1, 'why' => 'Bring problems straight to your manager. Gossip hurts the team and does not fix anything.'],
                    ['type' => 'lesson', 'title' => 'Who to ask', 'html' => '<ul><li><strong>Your store manager</strong> (Zak at Pico, Luis in Hollywood): refunds, big collections, a broken lock, and anything on your shift.</li><li><strong>Jon</strong>: discounts, or if the whole ERP goes down.</li><li><strong>Sarah</strong>: ERP and website updates (<a href="/bug-fixes" target="_blank">report a bug</a>), or anything, really.</li><li><strong>Fatteen</strong>: the schedule in <a href="https://app.getsling.com" target="_blank">Sling</a>, <a href="/help/earning-at-nivessa" target="_blank">payroll</a>, time off requests and customer service.</li><li><strong>Muhammad</strong>: computer and label printer problems, on WhatsApp at <a href="https://wa.me/8801723948653" target="_blank">+880 1723-948653</a>.</li></ul>'],
                    ['type' => 'sort', 'q' => 'Who handles each of these?', 'buckets' => ['Store manager', 'Jon', 'Fatteen'], 'items' => [['A customer wants a refund', 0], ['A question about next month\'s schedule', 2], ['Someone is selling a huge collection', 0], ['A customer spending $300 asks for a discount', 1], ['A question about your paycheck', 2], ['You are not sure what to work on next', 0]], 'why' => 'Your store manager is Zak at Pico and Luis in Hollywood. Go to them for refunds, big collections and anything on your shift. Jon approves discounts. Fatteen handles the schedule, payroll and time off.'],
                ],
            ],
            [
                'slug' => 'conduct-and-schedule', 'track' => 'everyone', 'minutes' => 5,
                'title' => 'Conduct, hours and time off',
                'summary' => 'The rules we are serious about, clocking in, and how scheduling works.',
                'guides' => ['code-of-conduct', 'shifts-and-sling', 'sick-leave-and-benefits', 'earning-at-nivessa'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'What we are serious about', 'html' => '<p>Trust is how Nivessa runs. Please never do any of these:</p><ul class="tr-never"><li>Taking cash or merchandise, or pricing items low for yourself.</li><li>Lying about a collection: what was bought or what was paid.</li><li>Buying from a customer privately, outside the store.</li><li>Clocking in for someone else, or recording hours that are not true.</li></ul><p>If you see any of this, please tell your manager. Reports are always confidential.</p>'],
                    ['type' => 'choice', 'q' => 'A customer offers to sell you a rare record after your shift, in the parking lot. What do you do?', 'options' => ['Buy it, since you are off the clock', 'Ask them to bring it into the store so it goes through our normal buying process', 'Give them a coworker\'s number'], 'answer' => 1, 'why' => 'Everything we buy goes through the store. Private deals with customers are not allowed.'],
                    ['type' => 'choice', 'q' => 'Your coworker is running five minutes late and texts you to clock them in. What do you do?', 'options' => ['Clock them in, it is only five minutes', 'Do not clock them in. Everyone clocks in for themselves', 'Clock them in and tell them later'], 'answer' => 1, 'why' => 'Each person clocks themselves in and out, with no exceptions.'],
                    ['type' => 'lesson', 'title' => 'Clocking in and out', 'html' => '<p>On your phone, open <a href="/clock" target="_blank">playlist.nivessa.com/clock</a> and tap <strong>Clock in</strong>. On the store computer, click <strong>Clock in</strong> at the top of the ERP and type your PIN.</p><p>Clock out for your lunch break and at the end of your shift.</p>'],
                    ['type' => 'lesson', 'title' => 'Your schedule', 'html' => '<ul><li>The schedule is in <a href="https://app.getsling.com" target="_blank">Sling</a>. We try to have it ready 2 weeks in advance. When Fatteen announces that the schedule is ready, please review it.</li><li>For a few days off, tell Fatteen <strong>and</strong> your store manager at least <strong>2 weeks</strong> ahead.</li><li>For 1 week or more, your store manager has to approve it first.</li><li>40 hours a week is the cap. Overtime needs approval first.</li></ul>'],
                    ['type' => 'choice', 'q' => 'You want three days off next month. What is the right way to ask?', 'options' => ['Tell Fatteen and your store manager at least 2 weeks ahead', 'Text a coworker to cover and leave it at that', 'Tell your manager the day before'], 'answer' => 0, 'why' => 'Two weeks gives us time to find cover. In an emergency, call your store manager as soon as you know.'],
                    ['type' => 'lesson', 'title' => 'Sick leave', 'html' => '<p>You earn 1 hour of <a href="/help/sick-leave-and-benefits" target="_blank">paid sick leave</a> for every 30 hours you work, starting on day one. You can start using it after 90 days. If you are sick, tell your manager as soon as you know, especially if you open or close.</p>'],
                    ['type' => 'choice', 'q' => 'When do you start earning sick leave?', 'options' => ['After 90 days', 'On your first day', 'After one year'], 'answer' => 1, 'why' => 'You earn it from day one and can start using it after 90 days.'],
                ],
            ],
            [
                'slug' => 'selling-on-the-floor', 'track' => 'everyone', 'minutes' => 6,
                'title' => 'Helping customers and selling',
                'summary' => 'How to greet people, start a conversation and recommend a second record.',
                'guides' => ['sales-training', 'customer-service-basics', 'floor-sales-lead'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Greet everyone', 'html' => '<p>Say hello to every person who walks in. "Hi, welcome in" or a nod is enough. If you are helping someone else, still look up so the new person knows you saw them.</p><p>A greeting makes people feel welcome, and it also puts off shoplifters.</p><div class="tr-meme"><img src="/img/training/meme-greet-no.svg" alt="A record staring at its phone"><p>Not looking up from your phone</p><img src="/img/training/meme-greet-yes.svg" alt="A record smiling and waving"><p>"Hi, welcome in!"</p></div>'],
                    ['type' => 'lesson', 'title' => 'Start a conversation', 'html' => '<p>Many people are looking for something specific and do not know if we have it. Try one of these:</p><ul><li>"Let me know if I can help you find anything."</li><li>"I\'m here if you need anything."</li><li>"Did you ever hear of this one?" when they stop on a record.</li></ul><p>If they want to be left alone, respect that and stay nearby.</p><p class="tr-key">Tip: Stay near a customer who is shopping, and they are more likely to ask you a question. Be available and approachable.</p><div class="tr-meme"><img src="/img/training/meme-near-no.svg" alt="A record hiding behind the counter"><p>Hiding behind the counter</p><img src="/img/training/meme-near-yes.svg" alt="A smiling record standing by a crate as someone asks a question"><p>Close by when they have a question</p></div>'],
                    ['type' => 'choice', 'q' => 'Someone has been digging in the jazz bins for ten minutes and has not looked up. What is the best move?', 'options' => ['Leave them alone until they come to the register', 'Stand next to them and list every jazz record we have', 'Stay nearby and say, "Let me know if I can help you find anything."'], 'answer' => 2, 'why' => 'One easy line opens the door without crowding them.'],
                    ['type' => 'lesson', 'title' => 'Look ready to help!', 'html' => '<p class="tr-key">This one is very important.</p><ul><li>Do not be buried in your phone on shift.</li><li>Do not be buried in Spotify, or on the computer doing other work, on shift.</li><li>Stay near customers without hovering.</li><li>Dress well, and avoid hoodies or anything that covers your face.</li><li>A customer always comes before pricing, listing or organizing.</li></ul>'],
                    ['type' => 'sort', 'q' => 'Would this make a customer feel welcome?', 'buckets' => ['Yes', 'No'], 'items' => [['Complimenting their band shirt', 0], ['Scrolling on your phone at the desk', 1], ['Telling them about a new release by an artist they are buying', 0], ['Chatting with a coworker while they wait', 1], ['Walking them to the right bin', 0]], 'why' => 'Small, genuine moments bring people back.'],
                    ['type' => 'lesson', 'title' => 'Recommend something!', 'html' => '<p>Look for a natural way to add to what they already love:</p><ul><li>A similar album or a new release by the same artist.</li><li>A current sale or markdown.</li><li>Something that protects their records, like a cleaning kit.</li><li>A few minutes at the listening station.</li></ul><p class="tr-key">Tip: You can earn sales commission when you hit your daily sales goal! See yours any time in <a href="/my-earnings" target="_blank">My Earnings</a>.</p>'],
                    ['type' => 'choice', 'q' => 'A customer is buying three used records. Which suggestion fits best?', 'options' => ['"Is that everything for you today?"', '"These are our best sellers this week. Want to add one?"', '"Great pick! We have another album by them in the used bins. Want me to grab it for you?"'], 'answer' => 2, 'why' => 'It starts with what they already love, so it feels like help and not a sales pitch. "Is that everything?" ends the conversation, and best sellers may have nothing to do with their taste.'],
                    ['type' => 'choice', 'q' => 'Someone says, "Jon said I can pick this up, it\'s already paid for." What do you do?', 'options' => ['Give it to them, since they know Jon\'s name', 'Do NOT give it to them. Call or text Jon first, and wait for the answer', 'Give it to them if they seem honest, then tell Jon later'], 'answer' => 1, 'why' => 'DO NOT give it to them. People have lied about this many times. Nothing leaves the store until Jon tells you directly that it is okay.'],
                ],
            ],
            [
                'slug' => 'safety-and-theft', 'track' => 'everyone', 'minutes' => 5,
                'title' => 'Safety and theft',
                'summary' => 'What to do when something feels wrong, and how to watch the floor.',
                'guides' => ['safety-and-suspicious-customers', 'filming-food-trucks-restroom'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Your safety comes first!', 'html' => '<p>If someone is aggressive or threatening:</p><ol><li>Firmly and loudly ask them to leave. Do not argue. If you do not feel safe, do not engage, and move somewhere safe.</li><li>In Hollywood, call or text the Hollywood Partnership at <strong><a href="tel:+15674599663">567-459-9663</a></strong>.</li><li>Tell Sarah or Jon right away to call the police and/or the Partnership.</li><li>Once it is safe, record what happened in <a href="https://nivessarecords.slack.com/archives/C090RGL1K5F" target="_blank">#incident-log</a>, and please add any photos.</li></ol><p class="tr-key">Please save <a href="tel:+15674599663">567-459-9663</a> in your phone now. The Hollywood Partnership often comes faster than the police.</p>'],
                    ['type' => 'choice', 'q' => 'A man walks into the Hollywood store yelling at customers. What do you do first?', 'options' => ['Stay at the register and wait to see if he calms down', 'Firmly and loudly ask him to leave, or call the Partnership if you are scared', 'Walk up to him and ask him what he is so upset about'], 'answer' => 1, 'why' => 'Tell him firmly and loudly to leave the store. If you are too scared to do that, that is okay: move somewhere safe and call the Partnership at 567-459-9663. Then tell Sarah or Jon, and record it in #incident-log.'],
                    ['type' => 'lesson', 'title' => 'Signs of theft', 'html' => '<p class="tr-key">This one is very important.</p><ul><li>Making piles of things they plan to steal. It usually takes them time to sort it out, so please be vigilant.</li><li>Moving items under clothing.</li><li>Avoiding eye contact while holding merchandise.</li><li><strong>Carrying a big stack with no sign of buying.</strong> Offer to ring them up right now.</li></ul><p><strong>If you have a feeling something is off, it probably is.</strong> Please watch them or ask them to leave.</p><p>Say hello. Being seen stops a lot of theft.</p>'],
                    ['type' => 'choice', 'q' => 'You think you saw someone slide a CD into their jacket. What do you do?', 'options' => ['Wait until they leave, then tell a coworker', 'Firmly say, "Please give that back."', 'Block the door and grab their jacket'], 'answer' => 1, 'why' => 'Say it firmly: "Please give that back." Never grab anyone or block the door. If you do not feel safe, move away and get help.'],
                    ['type' => 'lesson', 'title' => 'Store rules people will ask about', 'html' => '<ul><li><strong>Restroom:</strong> we do not have a public restroom. It is strictly employees only, even during events.<small>We have had very inappropriate things happen in our restroom, including drug use. It is NOT open to the public, and that includes the food trucks. We need to keep it nice for us.</small></li><li><strong>Filming:</strong> it must be booked and paid for first, through <a href="https://nivessa.com/venues" target="_blank">nivessa.com/venues</a>.</li><li><strong><span class="tr-mark">Important</span> Food trucks: they cannot park in front of the store.</strong> Ask them to move, and call parking enforcement if they refuse.</li></ul>'],
                    ['type' => 'sort', 'q' => 'Is this okay?', 'buckets' => ['Okay', 'Not okay'], 'items' => [['A regular asks to use our restroom', 1], ['A crew that booked through nivessa.com/venues starts filming', 0], ['Someone without a booking sets up a tripod for a shoot', 1], ['A food truck parks out front', 1]], 'why' => 'The restroom is for employees only, filming needs a booking, and food trucks have to move.'],
                    ['type' => 'choice', 'q' => 'You arrive to open and the lock looks broken. What do you do?', 'options' => ['Go in and check what is missing', 'Do not go in. Call your store manager right away', 'Go in, lock the door behind you and open as usual'], 'answer' => 1, 'why' => 'Someone could still be inside. Stay outside, somewhere safe, and call your store manager: Zak at Pico, Luis in Hollywood.'],
                ],
            ],
            // ---------------------------------------------------- register
            [
                'slug' => 'ring-up-a-sale', 'track' => 'register', 'minutes' => 7,
                'title' => 'Ringing up a sale',
                'summary' => 'The full sale, in the ERP and on Clover, every time.',
                'guides' => ['pos-ringing-up-a-customer'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'The most important rule', 'html' => '<p class="tr-key">Every sale goes in the <a href="/pos/create" target="_blank">ERP</a> <strong>and</strong> on Clover. That means cash and card.</p><p>If a cash sale never touches Clover, it looks like money is missing at close. If a sale skips the ERP, our stock is wrong.</p>'],
                    ['type' => 'lesson', 'title' => 'The sale, step by step', 'html' => '<p>Open <a href="/pos/create" target="_blank">the POS</a>. The numbers match the picture.</p><ol><li>Ask if they have an account. If not, offer our free rewards program. Name and phone is enough.</li><li>Scan each item. If there is no barcode, search the title or tap <strong>Item With No Barcode</strong>.</li><li>Check that the price matches the sticker.</li><li>Tap <strong>Cash</strong> or <strong>Card</strong>.</li><li>Type the amount in the <strong>yellow box</strong> into Clover. Clover adds the tax. Make sure it goes through.</li><li>Finish the sale in the ERP.</li><li>Offer a receipt by phone or email.</li></ol><img class="tr-shot" src="/img/training/pos-steps.webp" alt="The register screen, numbered: 1 customer, 2 scan, 3 price, 4 Cash or Card, 5 the yellow amount for Clover">'],
                    ['type' => 'choice', 'q' => 'Look at the register. Which amount do you type into Clover?', 'img' => '/img/training/pos-totals.webp', 'alt' => 'Subtotal $37.12, yellow box $37.10, total with tax $40.91', 'options' => ['$37.10, the amount in the yellow box', '$37.12, the subtotal', '$40.91, the total with tax'], 'answer' => 0, 'why' => 'Always type the amount in the yellow box. Clover adds the tax by itself, so typing the total with tax would charge the customer tax twice.'],
                    ['type' => 'choice', 'q' => 'A customer pays $22 in cash. Do you still use Clover?', 'options' => ['No, Clover is only for cards', 'Yes, cash sales go on Clover too', 'Only if they want a receipt'], 'answer' => 1, 'why' => 'Every sale goes on Clover, cash included, so the day balances.'],
                    ['type' => 'lesson', 'title' => 'Prices, discounts and refunds', 'html' => '<p class="tr-key">This is important!</p><ul><li>The sticker price is the price. If it is missing or looks wrong, ask a manager before you ring it.</li><li>Cashiers do not give discounts. The only standing discounts are <strong>10% off $300 or more, approved by Jon</strong>, and a <strong>7% military discount</strong>.</li><li>There are no cash discounts.</li><li>Refunds go to your store manager. <strong>Only sealed items can be returned, and a receipt is required.</strong> Used items cannot be returned.</li></ul>'],
                    ['type' => 'choice', 'q' => 'A customer asks, "Can you take 15% off if I pay cash?" What do you say?', 'options' => ['"Sure, for cash I can."', '"I can do 10%."', '"We don\'t do cash discounts, but I\'m happy to help you find something in your budget."'], 'answer' => 2, 'why' => 'There are no cash discounts. The only ones are 10% off $300 or more, approved by Jon, and a 7% military discount.'],
                    ['type' => 'choice', 'q' => 'Someone wants to return a used record they bought yesterday. What do you do?', 'options' => ['Refund it, since it was only yesterday', 'Kindly explain that used items cannot be returned, and get your store manager if they push back', 'Promise a refund for tomorrow'], 'answer' => 1, 'why' => 'Used items have no returns. Never promise a refund. Take it to your store manager.'],
                    ['type' => 'choice', 'q' => 'The ERP says $41.50 but Clover shows $14.50. What now?', 'options' => ['Fix it before the next customer. If you cannot, report it in #erp-bugs', 'Leave it for whoever closes', 'Take the difference out of the drawer'], 'answer' => 0, 'why' => 'The two must always match. Fix it right away while you remember the sale.'],
                    ['type' => 'choice', 'q' => 'A customer pulled a record from the Kallax under the bins and wants to buy it. What do you do?', 'options' => ['Ring it up like anything else', 'Check with a manager first, because it may be sold on Discogs', 'Say it is not for sale'], 'answer' => 1, 'why' => 'Kallax records are listed online. If a manager says yes and it sells, delete the Discogs listing right away.'],
                ],
            ],
            [
                'slug' => 'other-payments', 'track' => 'register', 'minutes' => 4,
                'title' => 'Store credit, gift cards, Zelle and Venmo',
                'summary' => 'The payments that work a little differently.',
                'guides' => ['store-credit', 'gift-cards', 'zelle-venmo-at-register'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Store credit', 'html' => '<p>Store credit is on the customer\'s record in the ERP. Add the customer to the sale and choose <strong><a href="/help/store-credit" target="_blank">Store Credit</a></strong> as the payment. If it does not cover everything, take the rest by cash or card.</p><p>If they say they have credit and you cannot find it, ask the store manager.</p>'],
                    ['type' => 'choice', 'q' => 'Where do you look up a customer\'s store credit?', 'options' => ['On their customer record in the ERP', 'In the old Google Sheet', 'On Clover'], 'answer' => 0, 'why' => 'The ERP is the only place to check. The old spreadsheet is not used anymore.'],
                    ['type' => 'lesson', 'title' => 'Selling a gift card', 'html' => '<p>The numbers match the pictures.</p><ol><li>On the <a href="/pos/create" target="_blank">register</a>, tap <strong>Sell a Gift Card</strong>. It is on the right side.</li><li>A box pops up. Type the amount the customer wants on the card, like 50.</li><li>The register gives you a code. Write the <strong>code</strong> and the <strong>amount</strong> on the card.</li><li>Tap <strong>Cash</strong> or <strong>Card</strong>.</li><li>Type the amount in the <strong>yellow box</strong> into Clover, then finish the sale in the ERP.</li></ol><p class="tr-key">The card does not work until the sale is finished. Sell one gift card per sale.</p><img class="tr-shot" src="/img/training/gift-sell-1.webp" alt="1: the Sell a Gift Card button on the right side of the register"><img class="tr-shot" src="/img/training/gift-sell-2.webp" alt="3: the code to write on the card, 4: Cash or Card, 5: the yellow amount for Clover">'],
                    ['type' => 'lesson', 'title' => 'When someone pays with a gift card', 'html' => '<p>Ring up the items first. The numbers match the pictures.</p><ol><li>Tap <strong>More</strong>.</li><li>Tap <strong>Gift Card</strong>.</li><li>Type the code from the card and tap <strong>Check</strong>. You will see how much is on it.</li><li>Look at <strong>Still Owed</strong>. If it is not $0, choose cash or card for the rest and follow the screen.</li><li>If it is $0, tap <strong>Finish sale</strong>.</li></ol><p>Any money left over stays on the card, so give the card back to the customer.</p><img class="tr-shot" src="/img/training/gift-pay-1.webp" alt="1: the More button, 2: Gift Card in the menu"><img class="tr-shot" src="/img/training/gift-pay-2.webp" alt="3: the gift card code and Check button, 4: Still Owed, 5: Finish sale">'],
                    ['type' => 'choice', 'q' => 'A customer wants to buy two gift cards. How do you do it?', 'options' => ['Add both to one sale', 'Finish one sale, then start a second one', 'Put the full amount on one card'], 'answer' => 1, 'why' => 'It is one gift card per sale.'],
                    ['type' => 'lesson', 'title' => 'Zelle and Venmo', 'html' => '<p>Tap <strong>More</strong>, then <strong><a href="/help/zelle-venmo-at-register" target="_blank">Zelle or Venmo</a></strong>. The customer sends the exact amount on the screen.</p><p>The money has to show in <strong>Nivessa\'s</strong> account before they leave. Please ask the customer to see their screen. If you cannot see the account, ask the store manager or Jon to check. Do not enter these on Clover.</p>'],
                    ['type' => 'choice', 'q' => 'A customer shows you a screenshot that says "Payment sent." What do you do?', 'options' => ['Hand over the records', 'Keep the items at the counter until the money shows in our account', 'Take a photo of the screenshot and let them go'], 'answer' => 1, 'why' => 'A screenshot or the customer\'s phone is not proof.'],
                ],
            ],
            [
                'slug' => 'opening-and-closing', 'track' => 'register', 'minutes' => 6,
                'title' => 'Opening, closing and cash',
                'summary' => 'Getting the store ready, closing your register and safe drops.',
                'guides' => ['opening-checklist', 'closing-checklist', 'shift-notes'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Opening', 'html' => '<p>Arrive at least <strong>15 minutes</strong> before we open. <a href="/clock" target="_blank">Clock in</a>, then follow the <a href="/opening-checklist" target="_blank">Opening Checklist</a> for your store and check off each step.</p><p>The goal is simple: lights and music on, floor clean, bins full, A-frame out, register counted.</p>'],
                    ['type' => 'choice', 'q' => 'We open at 11. When should you be at the store?', 'options' => ['11:00', '10:55', '10:45 or earlier'], 'answer' => 2, 'why' => 'Setup takes time, and customers come right when we open.'],
                    ['type' => 'lesson', 'title' => 'Safe drops', 'html' => '<p>When there is too much cash in the drawer, the extra goes in the safe, in $100 amounts. The ERP tells you how much to put in the safe.</p><p class="tr-key">Put your <strong>initials</strong>, the <strong>deposit #</strong> and the <strong>cash amount</strong> on every envelope.</p><p>Please count accurately, to make sure the deposit is actually what you are writing on the envelope.</p><img class="tr-shot" src="/img/training/safe-drop.webp" alt="The ERP says how much to put in the safe and shows the deposit # for the envelope">'],
                    ['type' => 'choice', 'q' => 'What do you write on the envelope before it goes in the safe?', 'options' => ['Your initials, the deposit # and the cash amount', 'Nothing, the ERP knows', 'Only the date'], 'answer' => 0, 'why' => 'It lets us match every envelope to the right person and shift.'],
                    ['type' => 'lesson', 'title' => 'Closing your register', 'html' => '<p class="tr-key">This is important!</p><p>Every cashier closes their own register. Tap <strong>Close Register</strong> at the top right of the <a href="/pos/create" target="_blank">register</a>. The numbers match the pictures.</p><ol><li>Count the drawer when the ERP asks and enter what is really there. If it is off, please say so.</li><li>Tell the next person what got done, what is left, and anything broken or running low. This posts your <a href="/help/shift-notes" target="_blank">shift notes</a> to <a href="https://app.slack.com/client" target="_blank">Slack</a>. If we are almost out of something, also put in a <a href="/supply-requests" target="_blank">supply request</a>.</li><li>Tap <strong>Close Register</strong>.</li></ol><img class="tr-shot" src="/img/training/close-1.webp" alt="1: type how many of each bill is in the drawer"><img class="tr-shot" src="/img/training/close-2.webp" alt="2: the shift note boxes, 3: the Close Register button">'],
                    ['type' => 'choice', 'q' => 'Your shift ends and the next cashier is waiting. Can you leave your register open for them?', 'options' => ['Yes, if they are in a hurry', 'No, close your own register first', 'Yes, if the cash looks right'], 'answer' => 1, 'why' => 'Closing your own drawer is required, so the count is always yours. You also get commission for your sales and listing work, so make sure it is all under your own name.'],
                    ['type' => 'lesson', 'title' => 'Closing the store', 'html' => '<p>Follow the <a href="/closing-checklist" target="_blank">Closing Checklist</a> for your store. Make sure every customer is out, the lights and signs are off, the A-frame is inside, and the doors and gate are locked. Then check the locks again.</p>'],
                    ['type' => 'sort', 'q' => 'Is this a good shift note?', 'buckets' => ['Helpful', 'Not enough'], 'items' => [['Shipped 5 packages, 20 more to go', 0], ['All good', 1], ['Almost out of plastic bags, I put in a supply request', 0], ['Quiet day', 1], ['Rock sign is broken, needs a reprint', 0]], 'why' => 'The next person should know exactly what is done and what they need to do. If we are almost out of something, like plastic bags, also put in a supply request in the ERP (Request a Supply).'],
                ],
            ],
            [
                'slug' => 'quick-answers', 'track' => 'register', 'minutes' => 6,
                'title' => 'Quick answers',
                'summary' => 'The questions staff ask most, with the answers.',
                'guides' => ['pos-ringing-up-a-customer', 'store-credit', 'computer-or-printer-issues'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Customers', 'html' => '<p><strong>Can they return it?</strong><br>Used items, generally no. Sealed items may qualify, but they need a receipt and approval first. Please don\'t promise a refund.</p><p><strong>Do we give military or student discounts, or take EBT?</strong><br>Military discount, yes: 7%. Please ask a manager to apply it. We don\'t give student discounts or take EBT.</p><p><strong>Do they get $5 for every $100 spent?</strong><br>Yes, as store credit for a future purchase, not cash. Their purchases have to be on their account.</p><p><strong>Can they use store credit online?</strong><br>Yes, at nivessa.com, with the same email or phone that\'s on their store account.</p>'],
                    ['type' => 'choice', 'q' => 'A customer wants to return a used magazine. What do you say?', 'options' => ['Explain that used items generally can\'t be returned', 'Give them a refund', 'Promise them store credit'], 'answer' => 0, 'why' => 'Used items generally can\'t be returned. Sealed items may qualify, with a receipt and approval.'],
                    ['type' => 'choice', 'q' => 'A customer spends $100 today. When can they use the $5?', 'options' => ['On a later purchase', 'On this purchase', 'They can take it as cash'], 'answer' => 0, 'why' => 'It is store credit for a future purchase, not cash.'],
                    ['type' => 'lesson', 'title' => 'Special orders', 'html' => '<p><strong>Can we special order it?</strong> Yes, in this order:</p><ol><li>Make sure it is in stock at Alliance or AMS (allmediasupply.com).</li><li>Charge the customer first: <strong>MSRP + $3</strong>.</li><li>Log it in <strong>In Store Orders</strong>.</li><li>Add it to a cart at Alliance or AMS.</li></ol><p>We text the customer when it arrives.</p>'],
                    ['type' => 'lesson', 'title' => 'Buying and pricing', 'html' => '<p><strong>Which eBay price do I use?</strong><br>The most recent sold price. Don\'t use the highest price or an asking price.</p><p><strong>How do I check a signed item?</strong><br>Compare the signature online and use the signed option on the buy form. If you\'re not sure it\'s real, ask a manager before you make an offer.</p><p><strong>The suggested price looks really high. Is it wrong?</strong><br>Not always. It can be high when nobody else is selling one. Ask a manager, and list it online instead of putting it on the floor.</p>'],
                    ['type' => 'choice', 'q' => 'eBay shows recent sales of $44 and $60. The $44 sale is the newest. Which do you use?', 'options' => ['$44', '$60', 'The highest asking price'], 'answer' => 0, 'why' => 'Use the most recent sold price, not the highest one.'],
                    ['type' => 'lesson', 'title' => 'In the ERP', 'html' => '<p><strong>Where are past sales?</strong><br>Sell, then Recent Sales Feed.</p><p><strong>I rang it up as card, but they paid cash.</strong><br>Ring it again correctly, then ask a manager to delete the wrong one.</p><p><strong>Do I take a website order out of stock?</strong><br>No, that happens automatically.</p><p><strong>How do I list something on Discogs?</strong><br>Find it in Products, click Discogs, choose the location, and put it in that spot.</p><p><strong>How much goes in the safe?</strong><br>It\'s on the Close Register screen.</p><p><strong>The printer won\'t print, or we need supplies.</strong><br>Check both ends of the printer cable, then ask the ERP chat for printer help. For supplies, send a Supply Request.</p>'],
                    ['type' => 'choice', 'q' => 'A website order just shipped. Do you remove it from stock?', 'options' => ['No, it\'s automatic', 'Yes, ring it up in the register', 'Yes, delete the product'], 'answer' => 0, 'why' => 'The ERP already took it out of stock when the order came in.'],
                ],
            ],
            // ---------------------------------------------------- product
            [
                'slug' => 'buying-collections', 'track' => 'product', 'minutes' => 7,
                'title' => 'Buying a collection',
                'summary' => 'From the first hello to a fair offer, and what we never buy.',
                'guides' => ['buy-collection-from-customer', 'consignment'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Contact info comes first', 'html' => '<p class="tr-key">Get their phone or email before anything else.</p><p>Even if we do not make a deal today, we can reach them again. Be warm, and treat their collection like it matters, because it does to them.</p>'],
                    ['type' => 'lesson', 'title' => 'How a buy goes', 'html' => '<ol><li>Get their phone or email.</li><li>Ask what they are hoping to get. Do not say a number first.</li><li>Ask if they want cash or store credit. We pay more in store credit.</li><li>Check the condition of each item.</li><li>Use the <a href="/buy-from-customer" target="_blank">Buy from Customer</a> form to work out the offer.</li><li>Agree on a price, finish the buy in the ERP and pay them.</li></ol>'],
                    ['type' => 'order', 'q' => 'Put the buy in order.', 'items' => ['Get their phone or email', 'Ask what they are hoping to get', 'Check the condition', 'Work out the offer in the buy form', 'Finish the buy in the ERP and pay them'], 'why' => 'Contact info always comes first, and we let them name a number before we do.'],
                    ['type' => 'choice', 'q' => 'A seller asks, "How much will you give me for this box?" What do you say first?', 'options' => ['"$50."', '"What were you hoping to get for it?"', '"We don\'t pay much for these."'], 'answer' => 1, 'why' => 'Their number is often lower than what you would have offered.'],
                    ['type' => 'choice', 'q' => 'A seller cannot decide between cash and store credit. What is true?', 'options' => ['They get more in store credit', 'They get more in cash', 'It is always the same'], 'answer' => 0, 'why' => 'Store credit pays more, so mention it every time.'],
                    ['type' => 'lesson', 'title' => 'What we do not buy', 'html' => '<ul><li><strong>Stolen items.</strong> Be careful with sealed items that have Target, Barnes &amp; Noble or Walmart stickers, when the seller is vague about where they came from. Say, "We aren\'t interested today." If you are not sure, call Jon.</li><li><strong>Weapons.</strong> Never.</li><li><strong>Poor condition.</strong> Mold, deep scratches and cracked records do not sell.</li></ul>'],
                    ['type' => 'sort', 'q' => 'What would you do with each one?', 'buckets' => ['Look at it', 'Pass'], 'items' => [['A crate of clean 70s rock records', 0], ['Ten sealed LPs with Target stickers, and the seller will not say where they are from', 1], ['A box of moldy records', 1], ['A record label employee with extra sealed copies', 0]], 'why' => 'Label employees do sell us extra stock, and that is fine. Pass on anything that looks stolen or is in bad shape.'],
                    ['type' => 'choice', 'q' => 'Someone calls with 2,000 records to sell. What do you do?', 'options' => ['Give them a price over the phone', 'Get their name, number, a few photos and a rough count, then tell your store manager the same day', 'Tell them it is too many'], 'answer' => 1, 'why' => 'Never quote a price on a big collection yourself. It goes to your store manager.'],
                    ['type' => 'lesson', 'title' => 'Consignment', 'html' => '<p>Sometimes we sell an item for someone and pay them <strong>60%</strong> after it sells. Take their full info, log it with a <a href="/help/consignment" target="_blank">consignment note</a>, and put a <strong>"C" sticker</strong> on every item. Without the sticker, we will not know to pay them.</p>'],
                ],
            ],
            [
                'slug' => 'grading-and-pricing', 'track' => 'product', 'minutes' => 7,
                'title' => 'Grading and pricing',
                'summary' => 'How to judge condition and find the right price.',
                'guides' => ['pricing-in-store'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'The Goldmine grades', 'html' => '<p>From best to worst:</p><ul class="tr-grades"><li><strong>M</strong> Mint</li><li><strong>NM</strong> Near Mint</li><li><strong>VG+</strong> Very Good Plus</li><li><strong>VG</strong> Very Good</li><li><strong>G+</strong> Good Plus</li><li><strong>G</strong> Good</li><li><strong>F</strong> Fair</li><li><strong>P</strong> Poor</li></ul><p>"Good" is not a good grade. We mostly want Mint to VG. G+ and below sells slowly.</p>'],
                    ['type' => 'order', 'q' => 'Tap the grades from best to worst.', 'items' => ['Near Mint (NM)', 'Very Good Plus (VG+)', 'Very Good (VG)', 'Good Plus (G+)', 'Poor (P)'], 'why' => 'NM, VG+, VG, G+, P. Grade honestly, because a customer will notice.'],
                    ['type' => 'lesson', 'title' => 'Find the exact version', 'html' => '<p>Scan the barcode on <a href="https://www.discogs.com" target="_blank">Discogs</a>. If you get more than one match, compare the label, cover, country, vinyl color and notes. One pressing can be worth hundreds more than another.</p>'],
                    ['type' => 'lesson', 'title' => 'Work out the price', 'html' => '<p class="tr-key">Discogs price for that condition + half of the lowest shipping cost</p><p>If the <a href="https://www.discogs.com" target="_blank">Discogs</a> price is $20 and the lowest shipping is $5, add $2.50. If the cover is worse than the record, take off 5 to 10%.</p><p>For everything that is not on Discogs, look at <strong>Sold</strong> listings on <a href="https://www.ebay.com" target="_blank">eBay</a>, not asking prices.</p>'],
                    ['type' => 'choice', 'q' => 'A record goes for $30 on Discogs and the lowest shipping is $6. What is the store price?', 'options' => ['$30', '$33', '$36'], 'answer' => 1, 'why' => 'Half of $6 is $3, and $30 plus $3 is $33.'],
                    ['type' => 'choice', 'q' => 'The record is Near Mint but the cover is worn. What do you do?', 'options' => ['Price it as if the record were worn too', 'Take 5 to 10% off the Near Mint price', 'Charge the full Near Mint price'], 'answer' => 1, 'why' => 'The record matters most. The cover only brings the price down a little.'],
                    ['type' => 'choice', 'q' => 'You are pricing a vintage band shirt. Where do you look?', 'options' => ['eBay, filtered to Sold', 'eBay asking prices', 'Discogs'], 'answer' => 0, 'why' => 'Sold prices show what people really paid.'],
                    ['type' => 'lesson', 'title' => 'Store floor or Discogs?', 'html' => '<p>If an item is worth <strong>more than $70</strong> and is not by one of our top 150 selling artists, it <a href="/help/list-on-discogs" target="_blank">goes on Discogs</a>. Rare and collector items go on Discogs too. Put them in the Discogs bin.</p>'],
                    ['type' => 'choice', 'q' => 'You find a $120 record by an artist we rarely sell. Where does it go?', 'options' => ['On the wall', 'In the Discogs bin', 'In the regular bins'], 'answer' => 1, 'why' => 'It is over $70 and not a top artist, so it has a better chance online.'],
                ],
            ],
            [
                'slug' => 'listing-and-new-stock', 'track' => 'product', 'minutes' => 7,
                'title' => 'Barcodes, new stock and listing',
                'summary' => 'Getting product into the ERP, onto the floor and onto Discogs.',
                'guides' => ['receive-ams-shipment', 'cataloging-older-inventory', 'list-on-discogs', 'photo-upload-fl-bins', 'floor-lead-checklist'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Everything gets a barcode', 'html' => '<p>Every item on the floor needs an ERP record and a barcode. It makes checkout fast and keeps our stock right.</p><ol><li>Search the title in <a href="/products" target="_blank">Products</a> first, because it may already be there.</li><li>If it is not, <a href="/products/create" target="_blank">add it</a> with the title, artist, format and condition.</li><li>Set the price.</li><li>Print the label and stick it on the top right of the cover.</li></ol><p>A quiet shift is the best time to do this. You also earn 2% when an item you listed sells in the store.</p>'],
                    ['type' => 'choice', 'q' => 'You are about to add a CD to the ERP. What do you do first?', 'options' => ['Search to see if it is already there', 'Create a new product right away', 'Write the price on it by hand'], 'answer' => 0, 'why' => 'Searching first avoids duplicates.'],
                    ['type' => 'lesson', 'title' => 'When an AMS shipment arrives', 'html' => '<p>New sealed stock comes from AMS in brown UPS boxes. Getting it on the floor comes before everything else you are pricing.</p><ol><li>Find the order in <a href="/purchases" target="_blank">Purchases</a>.</li><li>Check that the items match what is in the box.</li><li>Change the status to <strong>Received</strong>.</li><li>Print the labels and sticker each item, without covering the hype sticker.</li><li>Put them in the New Reissue bins.</li></ol>'],
                    ['type' => 'order', 'q' => 'Put the AMS steps in order.', 'items' => ['Find the order in Purchases', 'Check the items against the box', 'Mark it Received', 'Print and stick the labels', 'Put them in the New Reissue bins'], 'why' => 'Check before you mark it Received, because that is what changes our stock.'],
                    ['type' => 'choice', 'q' => 'An AMS box and a used collection both need to go out. Which is first?', 'options' => ['The collection', 'The AMS box', 'Whichever is smaller'], 'answer' => 1, 'why' => 'AMS is the top priority and collections are second.'],
                    ['type' => 'lesson', 'title' => 'Listing on Discogs', 'html' => '<ul><li>Match the <strong>exact</strong> <a href="/help/list-on-discogs" target="_blank">version</a>: label, cover, credits, stereo or mono, vinyl color.</li><li>Grade the record and the sleeve honestly.</li><li>The lowest price we list is $5.</li><li>Always set the <strong>location</strong>, and put the record in that same spot.</li></ul><p class="tr-key">We have lost hundreds of records to a wrong or missing location.</p>'],
                    ['type' => 'choice', 'q' => 'You listed a record and its location says A3, but A3 is full. What do you do?', 'options' => ['Put it in A4 and leave the listing', 'Put it somewhere with room and change the location in the listing to match', 'Leave it on the desk'], 'answer' => 1, 'why' => 'The listing and the shelf must always match, or no one will find it when it sells.'],
                    ['type' => 'lesson', 'title' => 'Keep the floor looking great', 'html' => '<ul><li>Records stand upright, with no leaning piles.</li><li>End caps, walls and windows are full.</li><li>No boxes where customers can see them.</li><li>Section signs are up and in the right place.</li><li>Never throw merchandise away without asking Jon. Old things can be worth money.</li></ul>'],
                    ['type' => 'choice', 'q' => 'You find a cracked, dusty box set in the back. What do you do?', 'options' => ['Throw it away', 'Ask Jon first', 'Put it out for $1'], 'answer' => 1, 'why' => 'It may still have value, so always ask before tossing anything.'],
                ],
            ],
            // ---------------------------------------------------- orders
            [
                'slug' => 'phones-and-texts', 'track' => 'orders', 'minutes' => 6,
                'title' => 'Phones and texts',
                'summary' => 'How to answer customers so they come in or buy.',
                'guides' => ['customer-service-basics'],
                'extra' => [['Phone Playbook', '/phone-playbook']],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Three things every time', 'html' => '<ol><li><strong>Be fast and warm.</strong> "Thanks for calling Nivessa Records! How can I help you?"</li><li><strong>Give a real answer the same day.</strong> Find out first, then send one reply.</li><li><strong>Invite them in.</strong> "Want us to hold it for you?"</li></ol><p>The words for almost every situation are in the <a href="/phone-playbook" target="_blank">Phone Playbook</a>. Keep it open while you work.</p>'],
                    ['type' => 'choice', 'q' => 'Someone texts, "Do you have Rumours on vinyl?" What do you do first?', 'options' => ['Reply, "Let me check!"', 'Check the ERP and have someone confirm it is on the shelf, then reply', 'Reply, "Please check our website."'], 'answer' => 1, 'why' => 'Send one reply with the real answer. Check both stores before you say no.'],
                    ['type' => 'choice', 'q' => 'Neither store has the record they want. What is the best reply?', 'options' => ['"No, sorry."', '"We don\'t have it right now, but I can special order it or text you when one comes in. Which would you like?"', '"Try another store."'], 'answer' => 1, 'why' => 'Never send a flat no. Always give them a next step.'],
                    ['type' => 'lesson', 'title' => 'Refunds and cancellations', 'html' => '<p class="tr-key">Never say yes or no to a refund until your store manager has given you an answer.</p><p>Ask your store manager first, then send the customer one reply with the answer the same day. Saying yes and then no really upsets people.</p>'],
                    ['type' => 'choice', 'q' => 'A customer texts, "I want my money back." What do you do?', 'options' => ['Say you will refund it today', 'Say we do not do refunds', 'Ask your store manager, then reply the same day with the answer'], 'answer' => 2, 'why' => 'Refunds go to your store manager, and the customer should hear one clear answer.'],
                    ['type' => 'lesson', 'title' => 'When someone is upset', 'html' => '<p>Start with, "So sorry about the hassle, I\'m here to help. Can you tell me what happened?" Do not argue or explain whose fault it was. If you cannot fix it, message Sarah the same day.</p>'],
                    ['type' => 'sort', 'q' => 'Who gets this one?', 'buckets' => ['Store manager', 'Sarah'], 'items' => [['A customer wants a refund', 0], ['A company wants to host an event with us', 1], ['Someone has 15 boxes of records to sell', 0], ['A label wants to partner with us', 1]], 'why' => 'Your store manager handles refunds and big collections. Sarah handles events and partnerships.'],
                    ['type' => 'choice', 'q' => 'Someone has about 12 records to sell and wants a price by text. What do you say?', 'options' => ['Ask for photos of every record', 'Invite them to bring the records to either store for a quote', 'Offer to come to their house'], 'answer' => 1, 'why' => 'For small collections, reply once and invite them in. We do not price by text or make house calls for a few records.'],
                ],
            ],
            [
                'slug' => 'shipping-orders', 'track' => 'orders', 'minutes' => 7,
                'title' => 'Packing and shipping orders',
                'summary' => 'Pull the right item, pack it well and send the tracking.',
                'guides' => ['ship-discogs-order', 'whatnot-orders', 'discogs-messages-and-returns'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Pull the order', 'html' => '<p>On <a href="https://www.discogs.com/sell/orders" target="_blank">Discogs</a>, only pull orders marked <strong>Payment Received</strong>. "Invoice Received" means they have not paid yet.</p><p>Use the location on the order to find the item. If it starts with <strong>HW</strong>, it is in Hollywood, so post it in #shipping on <a href="https://app.slack.com/client" target="_blank">Slack</a>.</p><p>If you cannot find something after about 5 minutes, leave a note on the order, move on and come back to it.</p>'],
                    ['type' => 'choice', 'q' => 'An order says "Invoice Received." Do you pull it?', 'options' => ['Yes, right away', 'No, they have not paid yet', 'Only if it is a small order'], 'answer' => 1, 'why' => 'Wait for Payment Received.'],
                    ['type' => 'choice', 'q' => 'The location on an order is HW25. What does that mean?', 'options' => ['It is in Hollywood, so post in #shipping', 'It is on shelf 25 at Pico', 'It is a heavy item'], 'answer' => 0, 'why' => 'HW means Hollywood.'],
                    ['type' => 'lesson', 'title' => 'Check it before you pack it', 'html' => '<p>Make sure it is the right item and the right version, that the condition matches the listing, and that a 2LP has both records. Read the customer\'s messages too, because they may have asked for a different address.</p>'],
                    ['type' => 'lesson', 'title' => 'Label and pack', 'html' => '<ul><li>In the US: <a href="https://ship.shipstation.com" target="_blank">ShipStation</a>. International: <a href="https://ship.pirateship.com" target="_blank">PirateShip</a>.</li><li>Use Media Mail unless the customer paid for faster shipping.</li><li>Brazil and Chile need the customer\'s tax ID (CPF or RUT).</li><li>A record mailer holds 1 to 6 records. CDs and cassettes go in bubble mailers.</li><li>Tape in both directions, and keep the barcode flat with no tape over it.</li><li>Over $50, add extra cardboard and a plastic bag.</li></ul>'],
                    ['type' => 'sort', 'q' => 'ShipStation or PirateShip?', 'buckets' => ['ShipStation', 'PirateShip'], 'items' => [['Los Angeles', 0], ['Brazil', 1], ['New York', 0], ['Germany', 1]], 'why' => 'US orders use ShipStation and international orders use PirateShip.'],
                    ['type' => 'choice', 'q' => 'You are making a label for a customer in Chile. What else do you need?', 'options' => ['Nothing', 'Their tax ID (RUT)', 'A photo of their passport'], 'answer' => 1, 'why' => 'Without the tax ID, customs will stop the package.'],
                    ['type' => 'choice', 'q' => 'You are packing Whatnot orders and one record has no username sticker. What do you do?', 'options' => ['Guess from the packing slips', 'Do not ship it. Ask the host first', 'Send it to the last buyer'], 'answer' => 1, 'why' => 'Sending a record to the wrong person is very hard to undo.'],
                    ['type' => 'choice', 'q' => 'A Discogs customer says the record is more worn than we said and wants $35 back. What do you do?', 'options' => ['Send the $35', 'Ask for photos, then check with Jon', 'Ignore it'], 'answer' => 1, 'why' => 'Ask for photos first. Any refund over $20 needs Jon.'],
                ],
            ],
            // ---------------------------------------------------- lead
            [
                'slug' => 'leading-the-team', 'track' => 'lead', 'minutes' => 6,
                'title' => 'Leading the team',
                'summary' => 'Setting the tone, giving feedback and training people well.',
                'guides' => ['store-manager-handbook'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Think like an owner', 'html' => '<p>Not everything has a written rule. When you are not sure, ask yourself what is best for the customer, the team and the business.</p><p class="tr-key">See it. Own it. Solve it.</p><p>Never assume someone else will handle it, or that Jon and Sarah already know.</p>'],
                    ['type' => 'lesson', 'title' => 'You set the tone', 'html' => '<p>People copy what they see. If you are on the floor, positive and working, they will be too. Sell well yourself, and turn the people around you into better sellers.</p>'],
                    ['type' => 'choice', 'q' => 'It is Saturday afternoon and the store is packed. Where should you be?', 'options' => ['In the back, listing records', 'On the floor, greeting people and closing sales', 'Behind the desk watching the cashier'], 'answer' => 1, 'why' => 'Weekends are when the month is won. Lead from the floor.'],
                    ['type' => 'lesson', 'title' => 'Giving feedback', 'html' => '<p>Do it the same shift, in private and calmly:</p><ol><li>Say what you saw.</li><li>Say why it matters.</li><li>Say what you need from now on.</li></ol><p>Point out what people do well, too. Hold everyone to the same standard, with no favorites.</p>'],
                    ['type' => 'choice', 'q' => 'A cashier keeps checking their phone while customers wait. What is the best thing to say?', 'options' => ['"You\'re always on your phone."', 'Nothing, and mention it at the end of the month', '"Can you please put your phone away and help me on the floor? Customers won\'t ask for help if we look busy."'], 'answer' => 2, 'why' => 'It is said right away, it is respectful, and it explains why.'],
                    ['type' => 'lesson', 'title' => 'Training a new hire', 'html' => '<ul><li><strong>Day 1 and 2:</strong> they watch you, then ring with you next to them.</li><li><strong>Day 3 and 4:</strong> they run the register with you nearby. Start on buying and pricing.</li><li><strong>Day 5 on:</strong> they handle the floor and register while you check in. Cover opening and closing.</li></ul><p>No one works alone until you have <strong>watched</strong> them do each job correctly without help. Finishing these modules is not enough by itself.</p>'],
                    ['type' => 'choice', 'q' => 'A new cashier finished every module with a perfect score. Can they close alone tonight?', 'options' => ['Yes, they passed', 'Not until you have watched them close correctly without help', 'Yes, if they feel ready'], 'answer' => 1, 'why' => 'The modules teach the rules. You sign off on the real thing.'],
                    ['type' => 'choice', 'q' => 'Someone makes the same mistake for the third time. What is it most likely?', 'options' => ['A training gap, so teach it again', 'Bad luck', 'Something to ignore'], 'answer' => 0, 'why' => 'Show them again. If it is about cash or honesty, bring in Jon and Sarah right away.'],
                ],
            ],
            [
                'slug' => 'running-the-store', 'track' => 'lead', 'minutes' => 6,
                'title' => 'Running the store',
                'summary' => 'Cash, coverage, the floor, and what to tell Jon and Sarah.',
                'guides' => ['store-manager-handbook', 'weekly-manager-report', 'hosting-events', 'floor-lead-checklist', 'computer-or-printer-issues'],
                'steps' => [
                    ['type' => 'lesson', 'title' => 'Check every shift', 'html' => '<ul><li>Every sale is in the ERP and on Clover, and the amounts match.</li><li>No discounts that Jon did not approve.</li><li>Every buy has the seller\'s contact info and used the <a href="/buy-from-customer" target="_blank">buy form</a>.</li><li>Every register is closed and balances. If it does not, find out why the same day.</li><li>The floor is clean, full and in order.</li></ul>'],
                    ['type' => 'choice', 'q' => 'The drawer is $40 short at close. When do you look into it?', 'options' => ['Tomorrow morning', 'The same day', 'At the end of the week'], 'answer' => 1, 'why' => 'It is much easier to find while people still remember the shift.'],
                    ['type' => 'lesson', 'title' => 'Change runs', 'html' => '<p>When the drawer is low on small bills, take <strong>$100 from the drawer</strong> to the bank. On the <a href="/pos/create" target="_blank">POS</a> menu, open <strong>Change run</strong> and tap both buttons: once when you take the money, and once when the change is back in the drawer.</p><p>Never take the $100 from the safe.</p>'],
                    ['type' => 'choice', 'q' => 'You came back with change but forgot the second button. What happens?', 'options' => ['Nothing', 'The drawer looks $100 short until it is logged', 'The register locks'], 'answer' => 1, 'why' => 'Always tap both buttons so the money going out and coming back is recorded.'],
                    ['type' => 'lesson', 'title' => 'Schedule and time off', 'html' => '<p>Fatteen builds the schedule. You approve trades in <a href="https://app.getsling.com" target="_blank">Sling</a>, and you approve any time off of <strong>1 week or more</strong>. In a last-minute emergency, help Fatteen find someone. Overtime always needs approval first.</p>'],
                    ['type' => 'choice', 'q' => 'An employee asks for 10 days off. Who approves it?', 'options' => ['Fatteen', 'You, the store manager', 'No one, they just mark it in Sling'], 'answer' => 1, 'why' => 'Anything of 1 week or more needs your approval first. Let them know their usual shifts may change if they are away more than a week.'],
                    ['type' => 'lesson', 'title' => 'What to bring to Jon and Sarah', 'html' => '<p>They should never be surprised by something you already knew. Tell them right away about safety problems, theft, missing cash, serious complaints, legal questions or a problem with an employee.</p><p>Each week, send the <a href="/help/weekly-manager-report" target="_blank">manager report</a>. Tell Jon what is selling, what is not, and what people keep asking for.</p>'],
                    ['type' => 'sort', 'q' => 'Handle it yourself, or tell Jon and Sarah right away?', 'buckets' => ['Handle it', 'Tell them now'], 'items' => [['Messy bins in the rock section', 0], ['You think someone is taking cash', 1], ['A cashier forgot to greet people', 0], ['A customer got hurt in the store', 1], ['A customer threatens to sue', 1]], 'why' => 'Fix the everyday things. Safety, money and legal problems go to them right away.'],
                    ['type' => 'choice', 'q' => 'The whole ERP goes down in the middle of a rush. What do you do?', 'options' => ['Keep ringing on Clover only', 'Call Jon right away', 'Close the store without telling anyone'], 'answer' => 1, 'why' => 'Sales that only go on Clover break our stock and reports. Get Jon immediately.'],
                ],
            ],
        ];
    }
}
