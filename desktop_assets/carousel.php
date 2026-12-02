<?php
function rpServiceCarousel(bool $forLogin): void
{
    $items = [
        ['workbench.webp', 'Құрылғыларды', 'жөндеу орталығы', 'Жөндеуге жазылу', 'Қабылдау уақытын таңдау', 'client_service.php'],
        ['courier-handoff.webp', 'Құрылғыңызды', 'курьерге тапсырыңыз', 'Курьер шақыру', 'Алып кетуге өтінім беру', 'client_service.php?delivery=courier'],
        ['service-ready.webp', 'Жөндеу нәтижесі', 'мен кепілдік', 'Талондар мен кепілдіктер', 'Өтінімдерімді ашу', 'client_service.php?tab=requests'],
    ];
    $id = $forLogin ? 'rp-welcome-slides' : 'rp-service-slides';
    ?>
    <section class="rp-carousel <?= $forLogin ? 'rp-carousel-hero' : 'rp-carousel-services' ?>" data-rp-carousel aria-label="<?= $forLogin ? 'RepairPro қызметтері' : 'Клиент қызметтері' ?>" aria-roledescription="карусель">
        <?php if ($forLogin): ?><span class="rp-carousel-brand rp-wordmark"><span class="rp-symbol" aria-hidden="true"></span>RepairPro</span><?php endif; ?>
        <div class="rp-carousel-track" id="<?= $id ?>" tabindex="0" aria-label="Қызметтерді парақтау">
        <?php foreach ($items as $index => [$image, $lead, $accent, $title, $action, $link]): ?>
            <div class="rp-slide" role="group" aria-roledescription="карточка" aria-label="<?= ($index + 1) . ' / ' . count($items) ?>">
            <?php if (!$forLogin): ?><a class="rp-slide-link" href="<?= $link ?>"><?php endif; ?>
                <img src="desktop_assets/<?= $image ?>" alt="" draggable="false" <?= $index===0 && $forLogin ? 'fetchpriority="high"' : 'decoding="async"' ?>>
                <div class="rp-slide-copy">
                <?php if ($forLogin): ?>
                    <p class="rp-slide-title"><?= $lead ?><br><span><?= $accent ?></span></p>
                <?php else: ?>
                    <h2 class="rp-slide-title"><?= $title ?></h2>
                    <span class="rp-slide-action"><?= $action ?><span aria-hidden="true">↗</span></span>
                <?php endif; ?>
                </div>
            <?php if (!$forLogin): ?></a><?php endif; ?>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="rp-carousel-controls" hidden>
            <button type="button" class="rp-slide-rotation" data-rotation aria-label="Автоматты ауысуды кідірту" aria-controls="<?= $id ?>"><span class="rp-rotation-icon" aria-hidden="true"></span><span data-rotation-label>Кідірту</span></button>
            <div class="rp-slide-dots" role="group" aria-label="Карточканы таңдау">
                <?php foreach ($items as $index => $item): ?><button type="button" class="rp-slide-dot" data-slide="<?= $index ?>" aria-label="<?= $item[3] ?>" aria-controls="<?= $id ?>"<?= $index === 0 ? ' aria-current="true"' : '' ?>><span></span></button><?php endforeach; ?>
            </div>
            <div class="rp-slide-arrows" role="group" aria-label="Карточкаларды ауыстыру">
                <button type="button" class="rp-slide-arrow" data-step="-1" aria-label="Алдыңғы карточка" aria-controls="<?= $id ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5m7-7-7 7 7 7"/></svg></button>
                <button type="button" class="rp-slide-arrow" data-step="1" aria-label="Келесі карточка" aria-controls="<?= $id ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14m-7-7 7 7-7 7"/></svg></button>
            </div>
        </div>
        <span class="rp-slide-announcement" role="status" aria-live="polite" aria-atomic="true"></span>
    </section>
    <?php
}
