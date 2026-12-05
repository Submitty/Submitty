import { getCurrentSemester } from '/cypress/support/utils.js';

describe('Peer Participation panel', () => {
    const gradeableId = 'grading_pdf_peer_homework';
    const teamGradeableId = 'grading_pdf_peer_team_homework';
    const peerGraderId = 'baliss';
    // Links for both graded and not graded students, so the tests don't depend on how many of each exist
    const studentLinks = '[data-testid="peer-participation-student-link"], [data-testid="peer-participation-ungraded-link"]';

    const openPanel = (anonymize, gradeable = gradeableId) => {
        // Same cookie the "Anonymize Student Names" checkbox on the Details page sets
        cy.setCookie('anon_mode', anonymize ? 'on' : 'off', { path: `/courses/${getCurrentSemester()}/sample` });
        cy.visit(['sample', 'gradeable', gradeable, 'grading', `grade?who_id=${peerGraderId}&sort=id&direction=ASC`]);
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
        cy.get(studentLinks).each(($link) => {
            const studentId = $link.text().trim();
            // Links use the student's anonymous ID, not the real ID that is shown
            cy.wrap($link).should('have.attr', 'href')
                .and('include', `/gradeable/${gradeableId}/grading/grade?who_id=`)
                .and('not.match', new RegExp(`who_id=${studentId}$`));
        });
        cy.get(studentLinks).first().then(($link) => {
            const studentId = $link.text().trim();
            cy.wrap($link).click();
            cy.get('[data-testid="grading-panel-student-name"]').should('contain', `(${studentId})`);
        });
    });

    it('should show the peer grading of each team member on team submissions', () => {
        // On a team gradeable, the grader's ID opens their team's submission
        openPanel(false, teamGradeableId);
        cy.get('[data-testid="grading-panel-student-name"]').invoke('text').then((text) => {
            const teamSize = Number(text.match(/Team.*\((\d+)\):/)[1]);
            cy.get('[data-testid="peer-participation-member"]').should('have.length', teamSize);
            cy.get('[data-testid="peer-participation-grader"]').should('have.length', teamSize);
        });
        cy.get('[data-testid="peer-participation-member"]').should('contain', peerGraderId);
        cy.get('[data-testid="peer-participation-grader"]').each(($grader) => {
            // Each member is either assigned teams to grade or told they have none
            const summary = $grader.find('[data-testid="peer-participation-summary"]');
            if (summary.length === 0) {
                cy.wrap($grader).find('[data-testid="peer-participation-not-assigned"]').should('contain', 'assigned any teams to grade');
                return;
            }
            const [graded, assigned, partial, ungraded] = summary.text()
                .match(/Graded (\d+) of (\d+) assigned teams? \((\d+) partially graded, (\d+) not graded\)/).slice(1).map(Number);
            expect(graded + partial + ungraded).to.eq(assigned);
            cy.wrap($grader).find('[data-testid="peer-participation-ungraded-link"]').should('have.length', ungraded);
        });
        cy.get('[data-testid="peer-participation-entry"]').each(($entry) => {
            cy.wrap($entry).should('contain', 'Team graded:');
        });
    });

    it('should link each listed team to their grading page', () => {
        openPanel(false, teamGradeableId);
        cy.get(studentLinks).each(($link) => {
            cy.wrap($link).should('have.attr', 'href').and('include', `/gradeable/${teamGradeableId}/grading/grade?who_id=`);
        });
        cy.get(studentLinks).first().then(($link) => {
            const anonId = $link.attr('href').split('who_id=')[1];
            cy.wrap($link).click();
            cy.url().should('include', `who_id=${anonId}`);
            cy.get('[data-testid="grading-panel-student-name"]').should('contain', 'Team');
        });
    });

    it('should only show anonymous IDs for team members and teams when anonymized', () => {
        openPanel(true, teamGradeableId);
        cy.get('[data-testid="peer-participation-member"]').should('not.contain', peerGraderId);
        cy.get(studentLinks).each(($link) => {
            cy.wrap($link).should('have.attr', 'href').and('match', new RegExp(`who_id=${$link.text().trim()}$`));
        });
    });

    it('should only show anonymous IDs when student names are anonymized', () => {
        openPanel(true);
        cy.get(studentLinks).each(($link) => {
            // The shown ID is the same anonymous ID the link uses
            cy.wrap($link).should('have.attr', 'href').and('match', new RegExp(`who_id=${$link.text().trim()}$`));
        });
        cy.get(studentLinks).first().then(($link) => {
            const anonId = $link.text().trim();
            cy.wrap($link).click();
            cy.url().should('include', `who_id=${anonId}`);
        });
    });
});
