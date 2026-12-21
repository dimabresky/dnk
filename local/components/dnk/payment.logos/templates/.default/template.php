<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

/** @var array $arResult */

$stripSrc = $arResult['STRIP_SRC'] ?? null;
$items = $arResult['ITEMS'] ?? [];
$badges = $arResult['BADGES'] ?? [];
$logos = [];

foreach ($items as $item) {
    $modifier = trim((string) ($item['class'] ?? ''));
    $item['class'] = 'dnk-payment-logos__img' . ($modifier !== '' ? ' ' . $modifier : '');
    $logos[] = $item;
}

foreach ($badges as $item) {
    $item['class'] = 'dnk-payment-logos__img dnk-payment-logos__img--badge';
    $logos[] = $item;
}

if ($stripSrc === null && $logos === []) {
    return;
}
?>
<section class="dnk-payment-logos" aria-label="<?= htmlspecialcharsbx(GetMessage('DNK_PAYMENT_LOGOS_ARIA_LABEL')) ?>">
    <?php if ($stripSrc !== null): ?>
        <div class="dnk-payment-logos__inner dnk-payment-logos__inner--strip">
            <img
                class="dnk-payment-logos__strip"
                src="<?= htmlspecialcharsbx($stripSrc) ?>"
                alt="<?= htmlspecialcharsbx((string) ($arResult['STRIP_ALT'] ?? '')) ?>"
                loading="lazy"
                decoding="async"
            >
        </div>
    <?php elseif ($logos !== []): ?>
        <div class="dnk-payment-logos__inner dnk-payment-logos__inner--row">
            <?php foreach ($logos as $item): ?>
                <span class="dnk-payment-logos__item">
                    <img
                        class="<?= htmlspecialcharsbx($item['class']) ?>"
                        src="<?= htmlspecialcharsbx($item['src']) ?>"
                        alt="<?= htmlspecialcharsbx($item['alt']) ?>"
                        loading="lazy"
                        decoding="async"
                    >
                </span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
