/* ==========================================================================
   Facebook-Style Multi-Photo Collage & 1-by-1 Lightbox Carousel
   Displays up to 5 tiles in a post (+N overlay on the 5th for 6–20 photos)
   and opens a full-screen 1-by-1 viewer with Back/Next buttons on the sides.
   ========================================================================== */
(function initNewsPhotoGallery() {
    if (window.NewsPhotoGallery) return;

    const registry = new Map();
    let seq = 0;

    let lbEl = null;
    let lbImg = null;
    let lbTitle = null;
    let lbCounter = null;
    let lbPrevBtn = null;
    let lbNextBtn = null;
    let lbThumbs = null;

    let activeImages = [];
    let activeTitle = '';
    let activeIndex = 0;
    let touchStartX = null;

    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function normalizeImages(input) {
        if (Array.isArray(input)) {
            return input.map((u) => String(u || '').trim()).filter(Boolean);
        }
        if (typeof input === 'string' && input.trim() !== '') {
            return [input.trim()];
        }
        return [];
    }

    function getPostImages(post) {
        if (!post || typeof post !== 'object') return [];
        if (Array.isArray(post.image_urls) && post.image_urls.length > 0) {
            return normalizeImages(post.image_urls);
        }
        return normalizeImages(post.image_url);
    }

    function registerGallery(images, title = '') {
        const list = normalizeImages(images);
        const id = `npg_${++seq}`;
        registry.set(id, { images: list, title: String(title || '') });
        return id;
    }

    /**
     * Render Facebook-style collage HTML (shows up to 5 tiles, with +N on the 5th tile).
     */
    function renderGrid(images, title = '', options = {}) {
        const list = normalizeImages(images);
        if (list.length === 0) return '';

        const galleryId = registerGallery(list, title);
        const total = list.length;
        const visibleCount = Math.min(total, 5);
        const extraCount = total > 5 ? total - 5 : 0;
        const compactClass = options.compact ? ' is-compact' : '';
        const extraClass = options.className ? ` ${options.className}` : '';

        const tilesHtml = list.slice(0, visibleCount).map((url, idx) => {
            const isOverflowTile = extraCount > 0 && idx === 4;
            return `
                <button type="button"
                        class="fb-collage-tile"
                        aria-label="View photo ${idx + 1} of ${total}"
                        onclick="event.stopPropagation(); window.NewsPhotoGallery.openById('${galleryId}', ${idx})">
                    <img src="${esc(url)}" alt="${esc(title || 'News photo')} (${idx + 1} of ${total})" loading="lazy">
                    ${isOverflowTile ? `<span class="fb-collage-more" aria-hidden="true">+${extraCount}<small>more</small></span>` : ''}
                </button>
            `;
        }).join('');

        return `<div class="fb-collage fb-collage--${visibleCount}${compactClass}${extraClass}" data-gallery-id="${galleryId}">${tilesHtml}</div>`;
    }

    function ensureLightboxDom() {
        if (lbEl) return;

        lbEl = document.createElement('div');
        lbEl.className = 'fb-lightbox';
        lbEl.hidden = true;
        lbEl.setAttribute('role', 'dialog');
        lbEl.setAttribute('aria-modal', 'true');
        lbEl.setAttribute('aria-label', 'Photo Viewer');
        lbEl.innerHTML = `
            <div class="fb-lb-topbar">
                <div class="fb-lb-title-group">
                    <span class="fb-lb-counter" id="fbLbCounter">1 / 1</span>
                    <h4 class="fb-lb-title" id="fbLbTitle"></h4>
                </div>
                <button type="button" class="fb-lb-close" id="fbLbClose" aria-label="Close viewer" title="Close (Esc)">&times;</button>
            </div>
            <div class="fb-lb-stage" id="fbLbStage">
                <button type="button" class="fb-lb-nav is-prev" id="fbLbPrev" aria-label="Previous photo" title="Back (Left Arrow)">
                    <i class="fas fa-chevron-left" aria-hidden="true"></i>
                </button>
                <img class="fb-lb-image" id="fbLbImg" src="" alt="Photo preview">
                <button type="button" class="fb-lb-nav is-next" id="fbLbNext" aria-label="Next photo" title="Next (Right Arrow)">
                    <i class="fas fa-chevron-right" aria-hidden="true"></i>
                </button>
            </div>
            <div class="fb-lb-thumbs" id="fbLbThumbs"></div>
        `;
        document.body.appendChild(lbEl);

        lbImg = lbEl.querySelector('#fbLbImg');
        lbTitle = lbEl.querySelector('#fbLbTitle');
        lbCounter = lbEl.querySelector('#fbLbCounter');
        lbPrevBtn = lbEl.querySelector('#fbLbPrev');
        lbNextBtn = lbEl.querySelector('#fbLbNext');
        lbThumbs = lbEl.querySelector('#fbLbThumbs');

        lbEl.querySelector('#fbLbClose').addEventListener('click', close);
        lbPrevBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            step(-1);
        });
        lbNextBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            step(1);
        });

        // Click backdrop outside image closes lightbox
        lbEl.querySelector('#fbLbStage').addEventListener('click', (e) => {
            if (e.target === e.currentTarget) close();
        });

        // Touch swipe support on mobile
        lbEl.addEventListener('touchstart', (e) => {
            touchStartX = e.changedTouches && e.changedTouches[0] ? e.changedTouches[0].clientX : null;
        }, { passive: true });
        lbEl.addEventListener('touchend', (e) => {
            if (touchStartX === null || !e.changedTouches || !e.changedTouches[0]) return;
            const dx = e.changedTouches[0].clientX - touchStartX;
            touchStartX = null;
            if (Math.abs(dx) > 45 && activeImages.length > 1) {
                step(dx < 0 ? 1 : -1);
            }
        }, { passive: true });

        document.addEventListener('keydown', (e) => {
            if (!lbEl || lbEl.hidden) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                close();
            } else if (e.key === 'ArrowLeft') {
                e.preventDefault();
                step(-1);
            } else if (e.key === 'ArrowRight') {
                e.preventDefault();
                step(1);
            }
        });
    }

    function renderActiveSlide() {
        if (!lbEl || activeImages.length === 0) return;
        const total = activeImages.length;
        activeIndex = ((activeIndex % total) + total) % total;

        lbImg.src = activeImages[activeIndex];
        lbImg.alt = `${activeTitle || 'News photo'} (${activeIndex + 1} of ${total})`;
        lbCounter.textContent = `${activeIndex + 1} / ${total}`;
        lbTitle.textContent = activeTitle || 'Photo Gallery';

        const showNav = total > 1;
        lbPrevBtn.hidden = !showNav;
        lbNextBtn.hidden = !showNav;

        if (lbThumbs) {
            lbThumbs.hidden = !showNav;
            if (showNav) {
                lbThumbs.querySelectorAll('.fb-lb-thumb').forEach((btn, idx) => {
                    const isActive = idx === activeIndex;
                    btn.classList.toggle('is-active', isActive);
                    if (isActive) {
                        btn.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
                    }
                });
            }
        }
    }

    function open(images, startIndex = 0, title = '') {
        const list = normalizeImages(images);
        if (list.length === 0) return;

        ensureLightboxDom();
        activeImages = list;
        activeTitle = String(title || '');
        activeIndex = Number.isFinite(Number(startIndex)) ? Number(startIndex) : 0;

        // Build thumbnails once per open
        if (lbThumbs) {
            lbThumbs.innerHTML = list.length > 1
                ? list.map((url, idx) => `
                    <button type="button" class="fb-lb-thumb" data-idx="${idx}" aria-label="Go to photo ${idx + 1}">
                        <img src="${esc(url)}" alt="Thumbnail ${idx + 1}">
                    </button>
                `).join('')
                : '';
            lbThumbs.querySelectorAll('.fb-lb-thumb').forEach((btn) => {
                btn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    activeIndex = Number(btn.dataset.idx) || 0;
                    renderActiveSlide();
                });
            });
        }

        renderActiveSlide();
        lbEl.hidden = false;
        document.body.style.overflow = 'hidden';
    }

    function openById(galleryId, startIndex = 0) {
        const entry = registry.get(galleryId);
        if (!entry) return;
        open(entry.images, startIndex, entry.title);
    }

    function step(delta) {
        if (activeImages.length <= 1) return;
        activeIndex += delta;
        renderActiveSlide();
    }

    function close() {
        if (!lbEl) return;
        lbEl.hidden = true;
        lbImg.removeAttribute('src');
        // Only unlock scroll if another modal isn't open underneath
        const newsModal = document.getElementById('alumniNewsDetailModal');
        if (!newsModal || newsModal.hidden) {
            document.body.style.overflow = '';
        }
    }

    window.NewsPhotoGallery = {
        MAX_IMAGES: 10,
        getPostImages,
        renderGrid,
        open,
        openById,
        step,
        close,
    };
})();
