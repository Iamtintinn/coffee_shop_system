<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/customer_menu.php';

$loginUrl = BASE_URL . '/modules/authentication/login.php';

$featuredProducts = [];
$promotions = [];
$loadError = '';

try {
    $stmt = $pdo->query("
        SELECT p.product_id, p.name, p.description, p.price, p.image, p.status,
               COALESCE(NULLIF(c.name, ''), 'Other') AS category_name
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.category_id
        WHERE p.status = 'available'
        ORDER BY p.name ASC
    ");
    $availableProducts = $stmt->fetchAll();

    $bestsellerPriority = [
        'caramel macchiato',
        'spanish latte',
        'cappuccino',
        'latte',
        'mocha frappe',
        'caramel frappe',
        'cookies & cream frappe',
        'matcha latte',
        'blueberry muffin',
        'cheesecake',
    ];

    usort($availableProducts, static function (array $a, array $b) use ($bestsellerPriority): int {
        $aRank = array_search(mb_strtolower((string) $a['name'], 'UTF-8'), $bestsellerPriority, true);
        $bRank = array_search(mb_strtolower((string) $b['name'], 'UTF-8'), $bestsellerPriority, true);
        $aRank = $aRank === false ? count($bestsellerPriority) : $aRank;
        $bRank = $bRank === false ? count($bestsellerPriority) : $bRank;
        return $aRank <=> $bRank;
    });

    $featuredProducts = array_slice($availableProducts, 0, 6);
} catch (Throwable $e) {
    error_log('Landing featured products load error: ' . $e->getMessage());
    $loadError = 'Our featured selection is being refreshed. Please visit the full menu for today’s available drinks.';
}

try {
    $stmt = $pdo->query("
        SELECT name, code, description, type, value, minimum_purchase, valid_from, valid_until
        FROM discounts
        WHERE status = 'active'
          AND value > 0
          AND (valid_from IS NULL OR valid_from <= CURDATE())
          AND (valid_until IS NULL OR valid_until >= CURDATE())
        ORDER BY discount_id ASC
    ");
    $promotions = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Landing promotions load error: ' . $e->getMessage());
    $promotions = [];
}

function landingDiscountLabel(array $discount): string
{
    $value = (float) ($discount['value'] ?? 0);
    if (($discount['type'] ?? '') === 'fixed') {
        return '₱' . number_format($value, 0) . ' OFF';
    }
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . '% OFF';
}

$landingCssVersion = @filemtime(__DIR__ . '/assets/css/landing.css') ?: '1';
$landingJsVersion = @filemtime(__DIR__ . '/assets/js/landing.js') ?: '1';

$store = [
    'address' => '123 Brew Street, Makati City, Metro Manila',
    'phone' => '+63 917 123 4567',
    'email' => 'hello@brewandbean.site.je',
    'hours' => [
        'Mon – Fri' => '6:00 AM – 9:00 PM',
        'Sat – Sun' => '7:00 AM – 10:00 PM',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#2a1a11">
    <meta name="description" content="Brew & Bean — your daily dose of happiness. Handcrafted coffee, freshly baked pastries, and a cozy café experience. Order online in seconds.">
    <title><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> | <?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></title>
<?php require __DIR__ . '/includes/favicon.php'; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=Playfair+Display:ital,wght@0,600;0,700;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/landing.css?v=<?= $landingCssVersion ?>">
</head>
<body>
    <a class="landing-skip-link" href="#main">Skip to content</a>

    <header class="landing-nav" id="landingNav">
        <div class="landing-nav-inner">
            <a class="landing-brand" href="<?= BASE_URL ?>/" aria-label="<?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> home">
                <span class="landing-brand-mark">
                    <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg" alt="">
                </span>
                <span class="landing-brand-text">
                    <strong><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></strong>
                    <small><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></small>
                </span>
            </a>

            <nav class="landing-nav-links" id="landingNavLinks" aria-label="Primary">
                <a class="landing-nav-link" href="#home">Home</a>
                <a class="landing-nav-link" href="#menu">Our Menu</a>
                <a class="landing-nav-link" href="#about">About Us</a>
                <a class="landing-nav-link" href="#contact">Contact</a>
            </nav>

            <div class="landing-nav-actions">
                <a class="landing-btn landing-btn-ghost" href="<?= htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8') ?>">Login</a>
            </div>

            <button type="button" class="landing-nav-toggle" id="landingNavToggle" aria-label="Toggle navigation" aria-expanded="false" aria-controls="landingNavLinks">
                <span></span><span></span><span></span>
            </button>
        </div>
    </header>

    <main id="main">
        <section class="landing-hero" id="home">
            <div class="landing-hero-media" role="img" aria-label="Freshly brewed coffee at Brew &amp; Bean"></div>
            <div class="landing-hero-overlay"></div>
            <div class="landing-hero-inner">
                <span class="landing-eyebrow">Freshly brewed · Made with love</span>
                <h1 class="landing-hero-title">Your Daily Dose<br>of <em>Happiness.</em></h1>
                <p class="landing-hero-text">At <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?>, we craft rich, aromatic coffee and freshly baked favorites in a warm, welcoming space. Come for the coffee, stay for the comfort.</p>
                <div class="landing-hero-actions">
                    <a class="landing-btn landing-btn-primary landing-btn-lg" href="#menu">Explore Our Menu</a>
                </div>
                <div class="landing-hero-stats">
                    <div><strong>15+</strong><span>Signature drinks</span></div>
                    <div><strong>100%</strong><span>Freshly prepared</span></div>
                    <div><strong>4.9★</strong><span>Customer love</span></div>
                </div>
            </div>
            <a class="landing-hero-scroll" href="#menu" aria-label="Scroll to menu">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/></svg>
            </a>
        </section>

        <section class="landing-section landing-featured" id="menu">
            <div class="landing-container">
                <div class="landing-section-head landing-reveal">
                    <span class="landing-eyebrow landing-eyebrow-dark">Bestsellers</span>
                    <h2 class="landing-section-title">Featured Favorites</h2>
                    <p class="landing-section-sub">The drinks and treats our regulars can’t get enough of — handcrafted fresh, every single day.</p>
                </div>

                <?php if ($loadError !== ''): ?>
                    <div class="landing-notice landing-reveal"><?= htmlspecialchars($loadError, ENT_QUOTES, 'UTF-8') ?></div>
                <?php elseif (empty($featuredProducts)): ?>
                    <div class="landing-notice landing-reveal">Fresh selections are coming soon. Explore the full menu for today’s available items.</div>
                <?php else: ?>
                    <div class="landing-product-grid">
                        <?php foreach ($featuredProducts as $product): ?>
                            <article class="landing-product-card landing-reveal">
                                <div class="landing-product-media">
                                    <img src="<?= htmlspecialchars(customerMenuImage($product['image'] ?? null, (string) $product['name']), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy" decoding="async">
                                    <span class="landing-product-tag"><?= htmlspecialchars($product['category_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <div class="landing-product-body">
                                    <div class="landing-product-meta">
                                        <h3><?= htmlspecialchars((string) $product['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                        <span class="landing-product-price"><?= htmlspecialchars(customerMenuPrice($product['price']), ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <p><?= htmlspecialchars((string) ($product['description'] ?: 'A Brew & Bean favorite, crafted fresh for you.'), ENT_QUOTES, 'UTF-8') ?></p>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="landing-center landing-reveal">
                    <p class="landing-menu-note">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                        Scan the official Brew &amp; Bean QR code in-store to view the full menu and order.
                    </p>
                </div>
            </div>
        </section>

        <section class="landing-section landing-about" id="about">
            <div class="landing-container landing-about-grid">
                <div class="landing-about-media landing-reveal">
                    <img src="<?= BASE_URL ?>/assets/images/cappuccino.jpeg" alt="A warm cup of cappuccino at the Brew &amp; Bean café" loading="lazy" decoding="async">
                    <div class="landing-about-badge">
                        <strong>Since 2015</strong>
                        <span>Serving the community<br>one cup at a time</span>
                    </div>
                </div>
                <div class="landing-about-copy landing-reveal">
                    <span class="landing-eyebrow landing-eyebrow-dark">About Us</span>
                    <h2 class="landing-section-title">More Than a Coffee Shop</h2>
                    <p>We believe great coffee brings people together. That’s why every cup at <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> is brewed with carefully sourced beans, prepared by passionate baristas, and served in a space designed to feel like home.</p>
                    <p>From the first morning espresso to late-afternoon pastries, we’re committed to quality, consistency, and the little moments that make your day better.</p>
                    <ul class="landing-about-list">
                        <li><span aria-hidden="true">✓</span> Premium, ethically sourced coffee beans</li>
                        <li><span aria-hidden="true">✓</span> Freshly baked pastries and desserts daily</li>
                        <li><span aria-hidden="true">✓</span> A cozy, welcoming atmosphere for everyone</li>
                    </ul>
                    <a class="landing-btn landing-btn-primary landing-btn-lg" href="#contact">Visit Us</a>
                </div>
            </div>
        </section>

        <section class="landing-section landing-why" id="why">
            <div class="landing-container">
                <div class="landing-section-head landing-reveal">
                    <span class="landing-eyebrow landing-eyebrow-dark">Why Choose Us</span>
                    <h2 class="landing-section-title">The Brew &amp; Bean Promise</h2>
                    <p class="landing-section-sub">Everything we do is built around one thing — an exceptional experience in every cup.</p>
                </div>
                <div class="landing-feature-grid">
                    <div class="landing-feature-card landing-reveal">
                        <span class="landing-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg>
                        </span>
                        <h3>Quality Coffee</h3>
                        <p>Rich, full-bodied coffee made from premium beans, roasted and brewed to perfection.</p>
                    </div>
                    <div class="landing-feature-card landing-reveal">
                        <span class="landing-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v6"/><path d="M4.93 10.93A2 2 0 0 1 7.76 8.1l.7.7a2 2 0 0 1 0 2.83l-.7.7a2 2 0 0 1-2.83 0z"/><path d="M2 14h4"/><path d="M19.07 10.93A2 2 0 0 0 16.24 8.1l-.7.7a2 2 0 0 0 0 2.83l.7.7a2 2 0 0 0 2.83 0z"/><path d="M18 14h4"/><path d="M12 22v-4"/></svg>
                        </span>
                        <h3>Freshly Prepared</h3>
                        <p>Every drink and dish is made to order, so it’s always fresh, warm, and delicious.</p>
                    </div>
                    <div class="landing-feature-card landing-reveal">
                        <span class="landing-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                        </span>
                        <h3>Cozy Café Experience</h3>
                        <p>A warm, inviting space to relax, catch up, or get some work done over great coffee.</p>
                    </div>
                    <div class="landing-feature-card landing-reveal">
                        <span class="landing-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/></svg>
                        </span>
                        <h3>Easy Online Ordering</h3>
                        <p>Skip the line — customize and order ahead online for quick pickup or dine-in.</p>
                    </div>
                </div>
            </div>
        </section>

        <?php if (!empty($promotions)): ?>
        <section class="landing-section landing-promo" id="promotions">
            <div class="landing-container">
                <div class="landing-section-head landing-reveal">
                    <span class="landing-eyebrow">Special Offers</span>
                    <h2 class="landing-section-title">Promotions &amp; Discounts</h2>
                    <p class="landing-section-sub">Limited-time treats to make your next visit even sweeter.</p>
                </div>
                <div class="landing-promo-grid">
                    <?php foreach ($promotions as $promotion): ?>
                        <article class="landing-promo-card landing-reveal">
                            <span class="landing-promo-badge"><?= htmlspecialchars(landingDiscountLabel($promotion), ENT_QUOTES, 'UTF-8') ?></span>
                            <h3><?= htmlspecialchars((string) $promotion['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                            <p><?= htmlspecialchars((string) ($promotion['description'] ?: 'Use code ' . $promotion['code'] . ' at checkout.'), ENT_QUOTES, 'UTF-8') ?></p>
                            <?php if (!empty($promotion['code'])): ?>
                                <span class="landing-promo-code">Code: <strong><?= htmlspecialchars((string) $promotion['code'], ENT_QUOTES, 'UTF-8') ?></strong></span>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <section class="landing-section landing-contact" id="contact">
            <div class="landing-container landing-contact-grid">
                <div class="landing-contact-copy landing-reveal">
                    <span class="landing-eyebrow landing-eyebrow-dark">Visit Us</span>
                    <h2 class="landing-section-title">Contact &amp; Location</h2>
                    <p class="landing-section-sub">Drop by for a freshly brewed cup — we’d love to see you.</p>

                    <ul class="landing-contact-list">
                        <li>
                            <span class="landing-contact-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                            </span>
                            <div><strong>Address</strong><span><?= htmlspecialchars($store['address'], ENT_QUOTES, 'UTF-8') ?></span></div>
                        </li>
                        <li>
                            <span class="landing-contact-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.9.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                            </span>
                            <div><strong>Phone</strong><span><?= htmlspecialchars($store['phone'], ENT_QUOTES, 'UTF-8') ?></span></div>
                        </li>
                        <li>
                            <span class="landing-contact-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 7l10 7 10-7"/></svg>
                            </span>
                            <div><strong>Email</strong><span><?= htmlspecialchars($store['email'], ENT_QUOTES, 'UTF-8') ?></span></div>
                        </li>
                        <li>
                            <span class="landing-contact-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            </span>
                            <div><strong>Opening Hours</strong>
                                <?php foreach ($store['hours'] as $day => $time): ?>
                                    <span><?= htmlspecialchars($day, ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars($time, ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endforeach; ?>
                            </div>
                        </li>
                    </ul>

                    <div class="landing-social">
                        <a href="#" aria-label="Brew &amp; Bean on Facebook" class="landing-social-link">
                            <svg viewBox="0 0 24 24" fill="currentColor"><path d="M22 12a10 10 0 1 0-11.56 9.88v-6.99H7.9V12h2.54V9.8c0-2.5 1.49-3.89 3.77-3.89 1.09 0 2.24.2 2.24.2v2.46h-1.26c-1.24 0-1.63.77-1.63 1.56V12h2.78l-.44 2.89h-2.34v6.99A10 10 0 0 0 22 12z"/></svg>
                        </a>
                        <a href="#" aria-label="Brew &amp; Bean on Instagram" class="landing-social-link">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="5"/><circle cx="12" cy="12" r="4"/><line x1="17.5" y1="6.5" x2="17.5" y2="6.5"/></svg>
                        </a>
                        <a href="#" aria-label="Brew &amp; Bean on TikTok" class="landing-social-link">
                            <svg viewBox="0 0 24 24" fill="currentColor"><path d="M16.5 3c.3 2 1.6 3.6 3.5 4.2v3a8.3 8.3 0 0 1-3.5-1v5.6a5.6 5.6 0 1 1-4.8-5.5v3.1a2.5 2.5 0 1 0 1.7 2.4V3h3.1z"/></svg>
                        </a>
                    </div>
                </div>

                <div class="landing-contact-map landing-reveal">
                    <iframe
                        title="Map showing the Brew &amp; Bean café location"
                        src="https://www.openstreetmap.org/export/embed.html?bbox=121.0300%2C14.5500%2C121.0500%2C14.5650&layer=mapnik&marker=14.5582%2C121.0395"
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade"></iframe>
                    <a class="landing-map-link" href="https://www.openstreetmap.org/?mlat=14.5582&mlon=121.0395#map=16/14.5582/121.0395" target="_blank" rel="noopener">Get Directions</a>
                </div>
            </div>
        </section>
    </main>

    <footer class="landing-footer">
        <div class="landing-container landing-footer-grid">
            <div class="landing-footer-brand">
                <a class="landing-brand" href="<?= BASE_URL ?>/" aria-label="<?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> home">
                    <span class="landing-brand-mark">
                        <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg" alt="">
                    </span>
                    <span class="landing-brand-text">
                        <strong><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></strong>
                        <small><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></small>
                    </span>
                </a>
                <p>Your daily dose of happiness — handcrafted coffee, fresh pastries, and a cozy space to call your own.</p>
                <div class="landing-social">
                    <a href="#" aria-label="Brew &amp; Bean on Facebook" class="landing-social-link">
                        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M22 12a10 10 0 1 0-11.56 9.88v-6.99H7.9V12h2.54V9.8c0-2.5 1.49-3.89 3.77-3.89 1.09 0 2.24.2 2.24.2v2.46h-1.26c-1.24 0-1.63.77-1.63 1.56V12h2.78l-.44 2.89h-2.34v6.99A10 10 0 0 0 22 12z"/></svg>
                    </a>
                    <a href="#" aria-label="Brew &amp; Bean on Instagram" class="landing-social-link">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="5"/><circle cx="12" cy="12" r="4"/><line x1="17.5" y1="6.5" x2="17.5" y2="6.5"/></svg>
                    </a>
                </div>
            </div>

            <div class="landing-footer-col">
                <h4>Quick Links</h4>
                <a href="#home">Home</a>
                <a href="#menu">Our Menu</a>
                <a href="#about">About Us</a>
                <a href="#contact">Contact</a>
            </div>

            <div class="landing-footer-col">
                <h4>Contact</h4>
                <p><?= htmlspecialchars($store['address'], ENT_QUOTES, 'UTF-8') ?></p>
                <p><?= htmlspecialchars($store['phone'], ENT_QUOTES, 'UTF-8') ?></p>
                <p><?= htmlspecialchars($store['email'], ENT_QUOTES, 'UTF-8') ?></p>
            </div>

            <div class="landing-footer-col">
                <h4>Opening Hours</h4>
                <?php foreach ($store['hours'] as $day => $time): ?>
                    <p><?= htmlspecialchars($day, ENT_QUOTES, 'UTF-8') ?><br><?= htmlspecialchars($time, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="landing-container landing-footer-bottom">
            <span>&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?>. All rights reserved.</span>
            <a href="<?= htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8') ?>">Staff Login</a>
        </div>
    </footer>

    <script src="<?= BASE_URL ?>/assets/js/landing.js?v=<?= $landingJsVersion ?>"></script>
</body>
</html>