/**
 * Product list: select all rows, and confirm a mass deletion (the other mass actions are reversible).
 */
import Modal from '@typo3/backend/modal.js';
import Severity from '@typo3/backend/severity.js';

const all = document.getElementById('wsc-select-all');
if (all) {
    all.addEventListener('change', () => {
        document.querySelectorAll('.wsc-select').forEach((box) => { box.checked = all.checked; });
    });
}

document.querySelectorAll('[data-wsc-confirm]').forEach((button) => {
    button.addEventListener('click', (event) => {
        const operation = document.getElementById('wsc-operation');
        if (!operation || operation.value !== 'delete' || button.dataset.wscConfirmed === '1') {
            return;
        }
        event.preventDefault();
        const modal = Modal.confirm(button.textContent.trim(), button.dataset.wscConfirm, Severity.warning);
        modal.addEventListener('confirm.button.ok', () => {
            modal.hideModal();
            button.dataset.wscConfirmed = '1';
            button.click();
        });
        modal.addEventListener('confirm.button.cancel', () => modal.hideModal());
    });
});
