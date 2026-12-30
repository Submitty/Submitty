import { exerciseRemoteMarkDeletion } from '../support/mark_conflict_scenario';

describe('Mark conflict resolution', () => {
    it('removes a remotely deleted mark and refreshes the remaining Vue selector', () => {
        cy.then(() => exerciseRemoteMarkDeletion()).should('deep.equal', {
            closeError: 'Unable to close component',
            removed: true,
            displayedOrder: '1',
            selected: true,
            shortcutMark: 9,
            clicksInEditMode: 0,
            clicks: [{ componentId: 1, markId: 9 }],
        });
    });
});
