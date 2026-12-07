<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Customer\AuthController;
use App\Http\Controllers\Customer\CartController;
use App\Http\Controllers\Customer\CheckoutController;
use App\Http\Controllers\Customer\HomeController;
use App\Http\Controllers\Customer\LocaleController;
use App\Http\Controllers\Customer\OrderController;
use App\Http\Controllers\Customer\OrderTrackingController;
use App\Http\Controllers\Customer\SearchController;
use App\Http\Controllers\Customer\ShopController;
use App\Http\Controllers\Customer\WishlistController;
use App\Http\Controllers\Seller\SellerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::middleware([\App\Http\Middleware\SetLocale::class])->group(function () {
    // Locale switching: the language links (GET) and the old form (POST) both land here
    Route::match(['get', 'post'], '/locale/switch', [LocaleController::class, 'switch'])->name('locale.switch');

    Route::get('/robots.txt', [\App\Http\Controllers\SitemapController::class, 'robots'])->name('robots');
    // Uploaded files: cPanel/LiteSpeed won't follow a docroot symlink, so the app serves them
    Route::get('/storage/{path}', [\App\Http\Controllers\StorageController::class, 'show'])->where('path', '.+')->name('storage.file');
    Route::get('/sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'sitemap'])->name('sitemap');
    Route::redirect('/refund', '/refund-policy', 301);
    Route::redirect('/privacy', '/privacy-policy', 301);
    Route::redirect('/contact', '/about', 301);

    // Storefront pages exist in both languages: English at these URLs, Dhivehi under /dv/...
    // ('localized' marks them for LocalePrefix / LocaleUrl; route() adds the prefix in Dhivehi).
    Route::group(['localized' => true], function () {
        // Public routes
        Route::get('/', [HomeController::class, 'index'])->name('home');
        Route::get('/shop', [ShopController::class, 'index'])->name('shop');
        Route::get('/products', [\App\Http\Controllers\Customer\ProductController::class, 'index'])->name('products.index');
        Route::get('/products/{product}', [\App\Http\Controllers\Customer\ProductController::class, 'show'])->name('products.show');
        Route::get('/categories', [\App\Http\Controllers\Customer\CategoryController::class, 'index'])->name('categories.index');
        Route::get('/categories/{category:slug}', [\App\Http\Controllers\Customer\CategoryController::class, 'show'])->name('categories.show');
        Route::get('/search', [SearchController::class, 'search'])->name('search');
        Route::get('/search/suggest', [SearchController::class, 'suggest'])->name('search.suggest')->middleware('throttle:60,1,search.suggest');
        Route::get('/brands', [\App\Http\Controllers\Customer\BrandController::class, 'index'])->name('brands.index');
        // Slugs; old name-based links (/brands/Dr.%20Martens) still resolve and redirect, hence ".+"
        Route::get('/brands/{brand}', [\App\Http\Controllers\Customer\BrandController::class, 'show'])->name('brands.show')->where('brand', '.+');
        Route::get('/deals', [ShopController::class, 'deals'])->name('deals');
        Route::get('/shops/{seller}', [ShopController::class, 'seller'])->name('sellers.show');
        Route::view('/help', 'pages.help')->name('help');

        // Policies (BML website requirements)
        Route::view('/terms', 'policies.terms')->name('policies.terms');
        Route::view('/refund-policy', 'policies.refunds')->name('policies.refunds');
        Route::view('/delivery-policy', 'policies.delivery')->name('policies.delivery');
        Route::view('/privacy-policy', 'policies.privacy')->name('policies.privacy');
        Route::view('/payment-security', 'policies.security')->name('policies.security');
        Route::view('/prohibited-items', 'policies.prohibited')->name('policies.prohibited');
        Route::view('/about', 'policies.about')->name('policies.about');
        Route::post('/products/{product}/stock-alert', [\App\Http\Controllers\Customer\StockAlertController::class, 'store'])->name('stock-alerts.store')->middleware('throttle:10,1,stock-alerts.store');
        Route::post('/newsletter', [\App\Http\Controllers\Customer\NewsletterController::class, 'store'])->name('newsletter.store')->middleware('throttle:10,1,newsletter.store');
        // Opening the link shows a button; pressing it (or a mail app's one-click unsubscribe) does it
        Route::match(['get', 'post'], '/newsletter/unsubscribe/{subscriber}', [\App\Http\Controllers\Customer\NewsletterController::class, 'unsubscribe'])->name('newsletter.unsubscribe')->middleware('signed')->whereNumber('subscriber');
        Route::match(['get', 'post'], '/newsletter/confirm/{subscriber}', [\App\Http\Controllers\Customer\NewsletterController::class, 'confirm'])->name('newsletter.confirm')->middleware('signed')->whereNumber('subscriber');
        Route::get('/compare', [\App\Http\Controllers\Customer\CompareController::class, 'index'])->name('compare');
        Route::post('/compare/{product}', [\App\Http\Controllers\Customer\CompareController::class, 'toggle'])->name('compare.toggle');
        Route::delete('/compare', [\App\Http\Controllers\Customer\CompareController::class, 'clear'])->name('compare.clear');

        // Cart: open to guests; checkout asks them to sign in and their cart comes along.
        Route::get('/cart', [CartController::class, 'index'])->name('cart');
        Route::post('/cart/add', [CartController::class, 'add'])->name('cart.add');
        Route::post('/cart/add-many', [CartController::class, 'addMany'])->name('cart.addMany');
        Route::put('/cart/update/{item}', [CartController::class, 'update'])->name('cart.update');
        Route::delete('/cart/remove/{item}', [CartController::class, 'remove'])->name('cart.remove');
        Route::post('/cart/clear', [CartController::class, 'clear'])->name('cart.clear');
        Route::post('cart/apply-voucher', [CartController::class, 'applyVoucher'])->name('cart.applyVoucher')->middleware('throttle:20,1,cart.applyVoucher'); // printed card codes can't be guessed by script
        Route::post('cart/remove-voucher', [CartController::class, 'removeVoucher'])->name('cart.removeVoucher');
        Route::post('cart/shop-code', [\App\Http\Controllers\Customer\ShopCodeController::class, 'apply'])->name('cart.shopCode.apply')->middleware('throttle:20,1,cart.shopCode.apply');
        Route::post('cart/shop-code/remove', [\App\Http\Controllers\Customer\ShopCodeController::class, 'remove'])->name('cart.shopCode.remove');
        Route::middleware('auth')->group(function () {
            Route::post('/products/{product}/reviews', [\App\Http\Controllers\Customer\ReviewController::class, 'store'])->name('reviews.store')->middleware('throttle:10,1,reviews.store');
            Route::post('/reviews/{review}/helpful', [\App\Http\Controllers\Customer\ReviewController::class, 'helpful'])->name('reviews.helpful')->middleware('throttle:30,1,reviews.helpful');
            Route::post('/products/{product}/questions', [\App\Http\Controllers\Customer\QuestionController::class, 'store'])->name('questions.store')->middleware('throttle:10,1,questions.store');
            Route::post('/questions/{question}/answer', [\App\Http\Controllers\Customer\QuestionController::class, 'answer'])->name('questions.answer');
            // Follow / unfollow a brand (its page's button; guests sign in and come back to the page)
            Route::post('/brands/{brand}/follow', [\App\Http\Controllers\Customer\BrandFollowController::class, 'store'])->name('brands.follow')->middleware('throttle:30,1,brands.follow');
            Route::delete('/brands/{brand}/follow', [\App\Http\Controllers\Customer\BrandFollowController::class, 'destroy'])->name('brands.unfollow')->middleware('throttle:30,1,brands.unfollow');
            Route::post('/cart/{item}/save-for-later', [CartController::class, 'saveForLater'])->name('cart.saveForLater');
            Route::post('/saved/{saved}/move-to-cart', [CartController::class, 'moveToCart'])->name('saved.moveToCart');
            Route::delete('/saved/{saved}', [CartController::class, 'removeSaved'])->name('saved.remove');
        });
    }); // end of the localized storefront group

    // Checkout: open to everyone (not under /dv); someone not signed in signs in right there (CheckoutController::signIn)
    Route::get('/checkout', [CheckoutController::class, 'index'])->name('checkout');

    // Authentication routes
    Route::middleware('guest')->group(function () {
        // The mobile number is the customer's sign-in (as on Bake & Grill); email + password is for staff and older accounts
        Route::get('/login', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'show'])->name('login');
        Route::get('/login/email', [AuthController::class, 'showLogin'])->name('login.email');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1,post-login');
        // Sign in with a code by SMS or email instead of a password (also the "forgot password" route by SMS)
        Route::get('/login/code', [\App\Http\Controllers\Customer\CodeLoginController::class, 'show'])->name('login.code');
        Route::post('/login/code', [\App\Http\Controllers\Customer\CodeLoginController::class, 'send'])->name('login.code.send')->middleware('throttle:5,1,login.code.send');
        Route::post('/login/code/verify', [\App\Http\Controllers\Customer\CodeLoginController::class, 'verify'])->name('login.code.verify')->middleware('throttle:10,1,login.code.verify');
        // A proved email typed on someone else's account: their choice (UnprovenEmailController)
        Route::get('/login/email-taken', [\App\Http\Controllers\Customer\UnprovenEmailController::class, 'show'])->name('login.email-taken');
        Route::post('/login/email-taken', [\App\Http\Controllers\Customer\UnprovenEmailController::class, 'release'])->name('login.email-taken.release')->middleware('throttle:5,1,login.email-taken.release');
        // Continue with a mobile number (as on Bake & Grill): password if set, otherwise an SMS code; new numbers sign up here
        // The old address of the sign-in page (GET only: Route::redirect answers every method, and with
        // the route cache on it caught the form's POST to /login/phone below, so Continue did nothing)
        Route::get('/login/phone', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'show'])->name('login.phone');
        Route::post('/login/phone', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'start'])->name('login.phone.start')->middleware('throttle:10,1,login.phone.start');
        Route::post('/login/phone/password', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'password'])->name('login.phone.password')->middleware('throttle:10,1,login.phone.password');
        Route::post('/login/phone/code', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'resend'])->name('login.phone.resend')->middleware('throttle:5,1,login.phone.resend');
        Route::post('/login/phone/sms-code', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'smsCode'])->name('login.phone.sms-code')->middleware('throttle:5,1,login.phone.sms-code');
        Route::post('/login/phone/email-code', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'emailCode'])->name('login.phone.email-code')->middleware('throttle:5,1,login.phone.email-code');
        Route::post('/login/phone/verify', [\App\Http\Controllers\Customer\PhoneLoginController::class, 'verify'])->name('login.phone.verify')->middleware('throttle:10,1,login.phone.verify');
        Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1,post-register');
        // Password reset
        Route::get('/forgot-password', [\App\Http\Controllers\Customer\PasswordResetController::class, 'request'])->name('password.request');
        Route::post('/forgot-password', [\App\Http\Controllers\Customer\PasswordResetController::class, 'email'])->name('password.email')->middleware('throttle:3,1,password.email');
    });
    // The emailed link also works while signed in: an account made with Google, Facebook or Apple sets its first password this way
    Route::get('/reset-password/{token}', [\App\Http\Controllers\Customer\PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [\App\Http\Controllers\Customer\PasswordResetController::class, 'update'])->name('password.update')->middleware('throttle:5,1,password.update');

    // 2FA routes
    Route::middleware('guest')->group(function () {
        Route::get('/2fa', [AuthController::class, 'show2FA'])->name('2fa.show');
        Route::post('/2fa/verify', [AuthController::class, 'verify2FA'])->name('2fa.verify')->middleware('throttle:5,1,2fa.verify');
    });

    // Verification routes
    Route::middleware('auth')->group(function () {
        Route::get('/verification/notice', [AuthController::class, 'showVerificationNotice'])->name('verification.notice');
        Route::post('/auth/send/email/otp', [AuthController::class, 'sendEmailOTP'])->name('auth.send.email.otp')->middleware('throttle:3,1,auth.send.email.otp');
        Route::post('/auth/verify/email/otp', [AuthController::class, 'verifyEmailOTP'])->name('auth.verify.email.otp')->middleware('throttle:5,1,auth.verify.email.otp');
        Route::post('/auth/verify/phone/otp', [AuthController::class, 'verifyPhoneOTP'])->name('auth.verify.phone.otp')->middleware('throttle:5,1,auth.verify.phone.otp');
    });

    // Authenticated user routes
    Route::middleware('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        // Account routes
        Route::get('/account', [\App\Http\Controllers\Customer\ProfileController::class, 'show'])->name('account');
        Route::get('/account/edit', [\App\Http\Controllers\Customer\ProfileController::class, 'edit'])->name('account.edit');
        Route::put('/account', [\App\Http\Controllers\Customer\ProfileController::class, 'update'])->name('account.update');
        Route::get('/account/setup', [\App\Http\Controllers\Customer\AccountSetupController::class, 'show'])->name('account.setup');
        Route::post('/account/setup', [\App\Http\Controllers\Customer\AccountSetupController::class, 'store'])->name('account.setup.store')->middleware('throttle:10,1,account.setup.store');
        Route::put('/account/password', [\App\Http\Controllers\Customer\ProfileController::class, 'updatePassword'])->name('account.password')->middleware('throttle:5,1,account.password');
        Route::post('/account/sign-out-everywhere', [\App\Http\Controllers\Customer\ProfileController::class, 'signOutEverywhere'])->name('account.sign-out-everywhere')->middleware('throttle:5,1,account.sign-out-everywhere');
        // Cart routes
        // Wishlist routes
        Route::get('/wishlist', [WishlistController::class, 'index'])->name('wishlist');
        Route::post('/wishlist/add/{product}', [WishlistController::class, 'add'])->name('wishlist.add');
        Route::delete('/wishlist/remove/{product}', [WishlistController::class, 'remove'])->name('wishlist.remove');
        Route::delete('/wishlist/clear', [WishlistController::class, 'clear'])->name('wishlist.clear');
        // Checkout routes
        Route::post('checkout/redeem-points', [CheckoutController::class, 'redeemPoints'])->name('checkout.redeemPoints');
        Route::post('checkout/remove-points', [CheckoutController::class, 'removePoints'])->name('checkout.removePoints');
        // Order routes
        Route::get('/orders', [OrderController::class, 'index'])->name('orders');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::get('/orders/{order}/live', [OrderController::class, 'live'])->name('orders.live')->middleware('throttle:60,1,orders.live');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
        Route::get('/orders/{order}/receipt', [OrderController::class, 'receipt'])->name('orders.receipt');
        Route::get('/orders/{order}/receipt.pdf', [OrderController::class, 'receiptPdf'])->name('orders.receipt.pdf')->middleware('throttle:10,1,orders.receipt.pdf');
        Route::post('/orders/{order}/receipt/email', [OrderController::class, 'emailReceipt'])->name('orders.receipt.email')->middleware('throttle:3,10,orders.receipt.email');
        Route::post('/orders/{order}/buy-again', [OrderController::class, 'buyAgain'])->name('orders.buyAgain');
        Route::post('/orders/{order}/back-to-cart', [OrderController::class, 'backToCart'])->name('orders.backToCart');
        Route::post('/orders/{order}/pay', [\App\Http\Controllers\Customer\BmlPaymentController::class, 'pay'])->name('payments.bml.pay')->middleware('throttle:10,1,payments.bml.pay');
        Route::post('/orders/{order}/parts/{part}/return', [\App\Http\Controllers\Customer\ReturnController::class, 'store'])->name('orders.returns.store')->middleware('throttle:10,1,orders.returns.store');
        Route::get('/returns/{return}/photo', [\App\Http\Controllers\Customer\ReturnController::class, 'photo'])->name('returns.photo');
        // Two-step sign-in setup
        Route::get('/profile/2fa/setup', [\App\Http\Controllers\Customer\ProfileController::class, 'twoFactor'])->name('profile.2fa.setup');
        Route::post('/profile/2fa/enable', [\App\Http\Controllers\Customer\ProfileController::class, 'enableTwoFactor'])->name('profile.2fa.enable')->middleware('throttle:5,1,profile.2fa.enable');
        Route::post('/profile/2fa/disable', [\App\Http\Controllers\Customer\ProfileController::class, 'disableTwoFactor'])->name('profile.2fa.disable')->middleware('throttle:5,1,profile.2fa.disable');
    });

    // BML sends the customer back here after the payment page (their session may have expired, so no auth)
    Route::get('/payments/bml/return/{order}/{token?}', [\App\Http\Controllers\Customer\BmlPaymentController::class, 'return'])->name('payments.bml.return')->middleware('throttle:30,1,payments.bml.return');

    // Public order tracking
    Route::get('track', [OrderTrackingController::class, 'form'])->name('order.track.form');
    Route::post('track', [OrderTrackingController::class, 'submit'])->name('order.track.submit')->middleware('throttle:10,1,order.track.submit');
    Route::get('track/order/{order}', [OrderTrackingController::class, 'show'])->name('order.track.show')->middleware('signed');

    // Seller routes
    // Seller application: the page answers anyone (it shows the admins' message while applications
    // are paused or hidden, with "Tell me when you reopen"); sending the form needs an account
    Route::get('/seller/apply', [\App\Http\Controllers\Seller\ApplicationController::class, 'create'])->name('seller.apply');
    Route::post('/seller/waitlist', [\App\Http\Controllers\Seller\ApplicationController::class, 'waitlist'])->name('seller.waitlist')->middleware('throttle:5,1,seller.waitlist');
    Route::middleware('auth')->group(function () {
        Route::post('/seller/apply', [\App\Http\Controllers\Seller\ApplicationController::class, 'store'])->name('seller.apply.store')->middleware('throttle:5,1,seller.apply.store');
    });

    Route::middleware(['auth', 'role:seller'])->prefix('seller')->name('seller.')->group(function () {
        Route::get('/dashboard', [SellerController::class, 'dashboard'])->name('dashboard');
        Route::resource('products', \App\Http\Controllers\Seller\ProductController::class)->except(['show']);
        Route::get('/orders', [SellerController::class, 'orders'])->name('orders');
        Route::get('/orders/{order}', [SellerController::class, 'showOrder'])->name('orders.show');
        Route::post('/orders/{order}/status', [SellerController::class, 'updateOrderStatus'])->name('orders.status');
        Route::get('/profile', [SellerController::class, 'profile'])->name('profile');
        Route::put('/profile', [SellerController::class, 'updateProfile'])->name('profile.update');
        Route::get('/analytics', [SellerController::class, 'analytics'])->name('analytics');
        Route::get('/questions', [SellerController::class, 'questions'])->name('questions');
        Route::get('/earnings', [SellerController::class, 'earnings'])->name('earnings');
        Route::get('/returns', [SellerController::class, 'returns'])->name('returns');
    });

    // Admin routes: staff only (admin sees all; support/finance get the routes listed in config/staff.php) and 2FA required
    Route::middleware(['auth', 'staff', 'staff.2fa'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('/dashboard', [AdminController::class, 'dashboard'])->name('dashboard');
        Route::get('/users', [AdminController::class, 'users'])->name('users');
        Route::get('/sellers', [AdminController::class, 'sellers'])->name('sellers');
        Route::get('/seller-applications', [\App\Http\Controllers\Admin\SellerApplicationsController::class, 'edit'])->name('seller-applications');
        Route::put('/seller-applications', [\App\Http\Controllers\Admin\SellerApplicationsController::class, 'update'])->name('seller-applications.update');
        Route::get('/products', [AdminController::class, 'products'])->name('products');
        Route::get('/orders', [AdminController::class, 'orders'])->name('orders');
        Route::get('/orders/{order}', [AdminController::class, 'showOrder'])->name('orders.show');
        Route::post('/orders/{order}/status', [AdminController::class, 'updateOrderStatus'])->name('orders.status');
        Route::post('/orders/{order}/payment', [AdminController::class, 'updatePayment'])->name('orders.payment');
        Route::post('/orders/{order}/parts/{part}/status', [AdminController::class, 'updatePartStatus'])->name('orders.parts.status');
        Route::post('/orders/{order}/parts/{part}/cancel', [AdminController::class, 'cancelPart'])->name('orders.parts.cancel'); // admins only (refunds): config/staff.php
        Route::post('/orders/{order}/bml-sync', [AdminController::class, 'syncBmlPayment'])->name('orders.bml-sync');
        Route::post('/orders/{order}/refunded', [AdminController::class, 'recordRefund'])->name('orders.refunded');
        Route::post('/orders/{order}/refund-approve', [AdminController::class, 'approveRefund'])->name('orders.refund-approve');
        Route::get('/analytics', [AdminController::class, 'analytics'])->name('analytics');
        Route::get('/settings', [AdminController::class, 'settings'])->name('settings');
        Route::put('/settings', [AdminController::class, 'updateSettings'])->name('settings.update');
        Route::post('/sellers/{seller}/approve', [AdminController::class, 'approveSeller'])->name('sellers.approve');
        Route::post('/sellers/{seller}/reject', [AdminController::class, 'rejectSeller'])->name('sellers.reject');
        Route::post('/sellers/{seller}/suspend', [AdminController::class, 'suspendSeller'])->name('sellers.suspend');
        Route::post('/products/{product}/approve', [AdminController::class, 'approveProduct'])->name('products.approve');
        Route::post('/products/{product}/reject', [AdminController::class, 'rejectProduct'])->name('products.reject');
        // Printed discount cards: a batch of single-use codes (before the resource, so "batches" is not a voucher id)
        Route::post('vouchers/batches', [\App\Http\Controllers\Admin\VoucherController::class, 'batch'])->name('vouchers.batch');
        Route::get('vouchers/batches/{batch}/print', [\App\Http\Controllers\Admin\VoucherController::class, 'printBatch'])->name('vouchers.batch.print')->where('batch', '[A-Za-z0-9-]+');
        Route::get('vouchers/batches/{batch}/export', [\App\Http\Controllers\Admin\VoucherController::class, 'exportBatch'])->name('vouchers.batch.export')->where('batch', '[A-Za-z0-9-]+');
        Route::resource('vouchers', \App\Http\Controllers\Admin\VoucherController::class)->except(['show']);

        Route::get('/payouts', [\App\Http\Controllers\Admin\PayoutController::class, 'index'])->name('payouts');
        Route::get('/payouts/sellers/{seller}/new', [\App\Http\Controllers\Admin\PayoutController::class, 'create'])->name('payouts.create');
        Route::post('/payouts/sellers/{seller}', [\App\Http\Controllers\Admin\PayoutController::class, 'store'])->name('payouts.store');
        Route::get('/payouts/{payout}', [\App\Http\Controllers\Admin\PayoutController::class, 'show'])->name('payouts.show');
        Route::post('/sellers/{seller}/commission', [\App\Http\Controllers\Admin\PayoutController::class, 'updateCommission'])->name('sellers.commission');
        Route::get('/returns', [\App\Http\Controllers\Admin\ReturnController::class, 'index'])->name('returns');
        Route::get('/returns/{return}', [\App\Http\Controllers\Admin\ReturnController::class, 'show'])->name('returns.show');
        Route::post('/returns/{return}/approve', [\App\Http\Controllers\Admin\ReturnController::class, 'approve'])->name('returns.approve');
        Route::post('/returns/{return}/reject', [\App\Http\Controllers\Admin\ReturnController::class, 'reject'])->name('returns.reject');
        Route::post('/returns/{return}/refunded', [\App\Http\Controllers\Admin\ReturnController::class, 'refunded'])->name('returns.refunded');
        Route::post('/returns/{return}/refund-approve', [\App\Http\Controllers\Admin\ReturnController::class, 'approveRefund'])->name('returns.refund-approve');
        Route::get('/legal', [\App\Http\Controllers\Admin\LegalPagesController::class, 'edit'])->name('legal');
        Route::put('/legal', [\App\Http\Controllers\Admin\LegalPagesController::class, 'update'])->name('legal.update');

        // Moderation: reviews, questions, newsletter signups
        Route::get('/reviews', [\App\Http\Controllers\Admin\ModerationController::class, 'reviews'])->name('reviews');
        Route::post('/reviews/{review}/toggle', [\App\Http\Controllers\Admin\ModerationController::class, 'toggleReview'])->name('reviews.toggle');
        Route::delete('/reviews/{review}', [\App\Http\Controllers\Admin\ModerationController::class, 'destroyReview'])->name('reviews.destroy');
        Route::get('/questions', [\App\Http\Controllers\Admin\ModerationController::class, 'questions'])->name('questions');
        Route::delete('/questions/{question}', [\App\Http\Controllers\Admin\ModerationController::class, 'destroyQuestion'])->name('questions.destroy');
        Route::get('/newsletter', [\App\Http\Controllers\Admin\ModerationController::class, 'newsletter'])->name('newsletter');
        Route::delete('/newsletter/{subscriber}', [\App\Http\Controllers\Admin\ModerationController::class, 'destroySubscriber'])->name('newsletter.destroy');
    });
});
