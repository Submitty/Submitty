import { getCurrentSemester } from '/cypress/support/utils.js';

describe('Peer Participation panel', () => {
    const gradeableId = 'grading_pdf_peer_homework';
    const teamGradeableId = 'grading_pdf_peer_team_homework';
    const peerGraderId = 'baliss';
    const member = '[data-testid="peer-participation-member"]';
    const grader = '[data-testid="peer-participation-grader"]';
    const targetLinks = '[data-testid="peer-participation-student-link"], [data-testid="peer-participation-ungraded-link"]';

    const openPanel = (anonymize, gradeable = gradeableId, whoId = peerGraderId) => {
        // Same cookie the "Anonymize Student Names" checkbox on the Details page sets
        cy.setCookie('anon_mode', anonymize ? 'on' : 'off', { path: `/courses/${getCurrentSemester()}/sample` });
        cy.visit(['sample', 'gradeable', gradeable, 'grading', `grade?who_id=${whoId}&sort=id&direction=ASC`]);
        cy.get('[data-testid="peer-participation-btn"]').click();
        cy.get('[data-testid="peer-participation"]').should('be.visible');
    };

    beforeEach(() => {
        cy.login('instructor');
    });

    it('should show how many assigned students have been graded', () => {
        openPanel(false);
        cy.get('[data-testid="peer-participation-summary"]').invoke('text').then((text) => {
            const [graded, assigned, partial, ungraded] = text
                .match(/Graded (\d+) of (\d+) assigned students? \((\d+) partially graded, (\d+) not graded\)/).slice(1).map(Number);
            expect(graded + partial + ungraded).to.eq(assigned);
            cy.get('[data-testid="peer-participation-ungraded-link"]').should('have.length', ungraded);
            // Partly graded students are labeled (unassigned students the grader started on can be too)
            cy.get('[data-testid="peer-participation-partially-graded"]').should('have.length.at.least', partial);
        });
    });

    it('should link each listed student to their grading page', () => {
        openPanel(false);
        cy.get(targetLinks).each(($link) => {
            const studentId = $link.text().trim();
            // Links use the student's anonymous ID, not the real ID that is shown
            cy.wrap($link).should('have.attr', 'href')
                .and('include', `/gradeable/${gradeableId}/grading/grade?who_id=`)
                .and('not.match', new RegExp(`who_id=${studentId}$`));
        });
        cy.get(targetLinks).first().then(($link) => {
            const studentId = $link.text().trim();
            cy.wrap($link).click();
            cy.get('[data-testid="grading-panel-student-name"]').should('contain', `(${studentId})`);
        });
    });

    it('should distinguish partial grading from ungraded assignments', () => {
        openPanel(false, gradeableId, 'efferm');
        cy.get('[data-testid="peer-participation-summary"]').should('contain', 'Graded 8 of 10 assigned students (1 partially graded, 1 not graded)');
        cy.contains('[data-testid="peer-participation-entry"]', 'farred')
            .find('[data-testid="peer-participation-partially-graded"]').should('contain', '1 of 4 components');
        cy.get('[data-testid="peer-participation-ungraded-link"]').should('have.text', 'runoli');
    });

    it('should count distinct assigned teams separately for each peer grader', () => {
        openPanel(false, teamGradeableId, 'adamsg');
        cy.get(member).should('have.length', 3);
        // Each member has ten assigned users, some of whom share a team.
        for (const [id, assigned, graded, ungraded] of [['adamsg', 10, 1, 9], ['aphacker', 8, 4, 4], ['beahaf', 9, 1, 8]]) {
            cy.contains(grader, id).closest(member).within(() => {
                cy.get('[data-testid="peer-participation-summary"]')
                    .should('contain', `Graded ${graded} of ${assigned} assigned teams (0 partially graded, ${ungraded} not graded)`);
                cy.get('[data-testid="peer-participation-entry"]').should('have.length', graded);
                cy.get('[data-testid="peer-participation-ungraded-link"]').should('have.length', ungraded);
                cy.get(targetLinks).then(($links) => {
                    expect(new Set([...$links].map((link) => link.href)).size).to.eq(assigned);
                });
            });
        }
        cy.contains(grader, 'adamsg').closest(member).within(() => {
            cy.get('[data-testid="peer-participation-component"]').should('have.length', 4)
                .and('contain', '1.5 / 5');
            cy.get('[data-testid="peer-participation-overall"]').should('contain', 'No overall comment');
            cy.contains('a', '_schads').click();
        });
        cy.get('[data-testid="grading-panel-student-name"]').should('contain', '(schads)');
        cy.get('[data-testid="submission-browser"]').invoke('attr', 'data-anon-submitter-id').then((id) => {
            cy.url().should('include', `/gradeable/${teamGradeableId}/grading/grade?who_id=${id}`);
        });
    });

    it('should anonymize graders by user and links by team', () => {
        openPanel(true, teamGradeableId, 'adamsg');
        cy.get(targetLinks).should('have.length', 27).each(($link) => {
            const targetId = $link.text().trim();
            expect(targetId).not.to.include('_');
            expect(new URL($link[0].href).searchParams.get('who_id')).to.eq(targetId);
        });
        // Compare the grader IDs with the anonymous team roster on the Details page.
        cy.setCookie('grading_view_sections', 'all');
        cy.get(grader).should('have.length', 3).then(($graders) => {
            const ids = [...$graders].map((el) => el.textContent.trim());
            expect(ids).to.deep.equal([...ids].sort());
            cy.get('[data-testid="submission-browser"]').invoke('attr', 'data-anon-submitter-id').then((teamId) => {
                cy.visit(['sample', 'gradeable', teamGradeableId, 'grading', 'details']);
                cy.contains('[data-testid="grade-table"] td', teamId).next().invoke('text').then((text) => {
                    expect(ids).to.deep.equal(text.trim().split(', ').sort());
                });
            });
        });
    });

    it('should only show anonymous IDs when student names are anonymized', () => {
        openPanel(true);
        cy.get(targetLinks).each(($link) => {
            // The shown ID is the same anonymous ID the link uses
            cy.wrap($link).should('have.attr', 'href').and('match', new RegExp(`who_id=${$link.text().trim()}$`));
        });
        cy.get(targetLinks).first().then(($link) => {
            const anonId = $link.text().trim();
            cy.wrap($link).click();
            cy.url().should('include', `who_id=${anonId}`);
        });
    });
});
