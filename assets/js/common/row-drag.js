/**
 * Reordering the rows of a table body by dragging one of them, or with the arrow keys.
 *
 * The moved row itself never leaves the document: its neighbours are put on its other
 * side instead. A row that is taken out and put back loses the pointer capture, which ends
 * the drag, and the keyboard focus on its handle.
 */

/** Distance from the top or bottom of the window, in pixels, at which a drag starts to scroll the page. */
const SCROLL_EDGE = 56;
const SCROLL_STEP = 12;

/**
 * Moves the row one place up (direction < 0) or down.
 *
 * @returns {boolean} false when the row is already first or last
 */
export function moveRow(row, direction) {
    const neighbour = direction < 0 ? row.previousElementSibling : row.nextElementSibling;
    if (!neighbour) {
        return false;
    }
    if (direction < 0) {
        row.after(neighbour);
    } else {
        row.before(neighbour);
    }
    return true;
}

function middle(element) {
    const box = element.getBoundingClientRect();
    return box.top + box.height / 2;
}

/** Moves the row past every neighbour whose middle the pointer has crossed. */
function follow(row, y) {
    let moved = false;
    while (row.previousElementSibling && y < middle(row.previousElementSibling)) {
        moved = moveRow(row, -1);
    }
    while (row.nextElementSibling && y > middle(row.nextElementSibling)) {
        moved = moveRow(row, 1);
    }
    return moved;
}

/** The element that scrolls the row vertically: the nearest ancestor that does, or the page. */
function scroller(row) {
    for (let element = row.parentElement; element && element !== document.body; element = element.parentElement) {
        const overflow = getComputedStyle(element).overflowY;
        if ((overflow === 'auto' || overflow === 'scroll') && element.scrollHeight > element.clientHeight) {
            return element;
        }
    }
    return document.scrollingElement;
}

/**
 * Starts dragging a row. Call it from the pointerdown event of the row's handle.
 *
 * The handle needs `touch-action: none`, otherwise a finger scrolls the page instead.
 *
 * @param {PointerEvent} event
 * @param {HTMLElement} row
 * @param {() => void} onMove called each time the row has changed place
 */
export function startRowDrag(event, row, onMove) {
    if (event.pointerType === 'mouse' && event.button !== 0) {
        return;
    }
    const handle = event.currentTarget;
    // No text selection, and no drag of the page's own, while the row is moved.
    event.preventDefault();
    handle.setPointerCapture(event.pointerId);
    row.classList.add('is-dragging');

    const scrolled = scroller(row);
    let y = event.clientY;
    let frame = null;

    // Runs every frame, not on pointer moves: a pointer held still at the edge keeps scrolling.
    const step = () => {
        // 'instant': with the page's smooth scrolling each small step would start an animation of its own.
        if (y < SCROLL_EDGE) {
            scrolled.scrollBy({ top: -SCROLL_STEP, behavior: 'instant' });
        } else if (y > window.innerHeight - SCROLL_EDGE) {
            scrolled.scrollBy({ top: SCROLL_STEP, behavior: 'instant' });
        }
        if (follow(row, y)) {
            onMove();
        }
        frame = requestAnimationFrame(step);
    };
    const track = (moveEvent) => {
        y = moveEvent.clientY;
    };
    // Fires after pointerup and pointercancel alike.
    const stop = () => {
        cancelAnimationFrame(frame);
        // A quick flick can end before a frame has run.
        if (follow(row, y)) {
            onMove();
        }
        row.classList.remove('is-dragging');
        handle.removeEventListener('pointermove', track);
        handle.removeEventListener('lostpointercapture', stop);
    };
    handle.addEventListener('pointermove', track);
    handle.addEventListener('lostpointercapture', stop);
    frame = requestAnimationFrame(step);
}
