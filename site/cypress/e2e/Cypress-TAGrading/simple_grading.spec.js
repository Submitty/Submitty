import { verifyWebSocketStatus } from '../../support/utils';

function accurateSectionHeaders(sectionType, sectionLimit) {
    let sectionNumber = 1;
    cy.get('[data-testid="gradeable-sections"]').each(($element) => {
        // Specific number of sections then a group with no section,
        // so set sectionNumber to the string 'NULL'
        if (sectionNumber > sectionLimit) {
            sectionNumber = 'NULL';
        }
        cy.wrap($element).should('contain.text', sectionType.concat(' ', sectionNumber));
        sectionNumber++;
    });
}

describe('Test cases revolving around simple grading lab', () => {
    ['ta', 'instructor'].forEach((user) => {
        it(`${user} should have grader submission options`, () => {
            cy.login(user);
            cy.visit(['sample', 'gradeable', 'grading_lab_rotating', 'grading']);
            accurateSectionHeaders('Students Assigned to Rotating Section', 5);
            cy.visit(['sample', 'gradeable', 'grading_lab', 'grading']);
            accurateSectionHeaders('Students Enrolled in Registration Section', 10);
            cy.get('#cell-1-0-0').invoke('attr', 'data-score').then((initialValue) => {
                verifyWebSocketStatus();
                cy.get('#cell-1-0-0').click();
                if (initialValue === '0') {
                    cy.get('#cell-1-0-0').should('have.attr', 'data-score', '1');
                }
                else if (initialValue === '0.5') {
                    cy.get('#cell-1-0-0').should('have.attr', 'data-score', '0');
                }
                else if (initialValue === '1') {
                    cy.get('#cell-1-0-0').should('have.attr', 'data-score', '0.5');
                }
            });
            // Check Settings Tab
            cy.get('#settings-btn').click({ force: true });
            cy.get('#settings-popup').should('have.attr', 'style', '');
            cy.get('#settings-popup').find('[data-testid="close-button"]').click({ multiple: true });
            cy.get('#settings-popup').should('have.attr', 'style', 'display: none;');

            // Check Statistics Tab
            cy.get('#simple-stats-btn').click({ force: true });
            cy.get('#simple-stats-popup').should('have.attr', 'style', 'display: block;');
            cy.get('#simple-stats-popup').find('[data-testid="close-button"]').click({ multiple: true });
            cy.get('#settings-popup').should('have.attr', 'style', 'display: none;');
        });
    });
});

describe('Test cases revolving around simple grading test', () => {
    before(() => {
        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        cy.login('instructor');
        // reset values
        cy.get('#cell-1-0-0').clear();
        cy.get('#cell-1-0-0').type('2');
        cy.get('#cell-1-0-1').clear();
        cy.get('#cell-1-0-1').type('2.5');
        cy.get('#total-1-0').click();
        cy.logout();
    });

    ['ta', 'instructor'].forEach((user) => {
        beforeEach(() => {
            cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        });

        it(`${user} should have grader submission options`, () => {
            cy.login(user);
            accurateSectionHeaders('Students Enrolled in Registration Section', 10);
            cy.get('#cell-1-0-0').invoke('attr', 'data-origval').then((initialValue) => {
                cy.get('#cell-1-0-1').invoke('attr', 'data-origval').then((cell2) => {
                    cy.get('#total-1-0').invoke('text').then((text) => {
                        const expectedValue = parseFloat(initialValue) + parseFloat(cell2);
                        expect(parseFloat(text)).to.equal(expectedValue);
                    });
                });
            });

            // Test different people can grade the same cell
            verifyWebSocketStatus();
            cy.get('#cell-1-0-0').clear();
            cy.get('#cell-1-0-0').type('3.4');
            cy.get('#cell-1-0-1').clear();
            cy.get('#cell-1-0-1').type('3.4');
            cy.get('#total-1-0').click();
            cy.get('#total-1-0').should('contain.text', '6.8');

            // Check Settings Tab
            cy.get('#settings-btn').click({ force: true });
            cy.get('#settings-popup').should('have.attr', 'style', '');
            cy.get('#settings-popup').find('[data-testid="close-button"]').click({ multiple: true });
            cy.get('#settings-popup').should('have.attr', 'style', 'display: none;');

            // Check Statistics Tab
            cy.get('#simple-stats-btn').click({ force: true });
            cy.get('#simple-stats-popup').should('have.attr', 'style', 'display: block;');
            cy.get('#simple-stats-popup').find('[data-testid="close-button"]').click({ multiple: true });
            cy.get('#settings-popup').should('have.attr', 'style', 'display: none;');
        });
    });
});

describe('Test cases for auto-expand rows in simple grading', () => {
    ['grader', 'ta', 'instructor'].forEach((user) => {
        it(`${user} should see Auto-Expand Rows checkbox on checkpoint and numeric grading pages`, () => {
            cy.login(user);
            cy.visit(['sample', 'gradeable', 'grading_lab', 'grading']);
            cy.get('#expand-row-heights').should('be.visible');

            cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
            cy.get('#expand-row-heights').should('be.visible');
        });
    });

    it('keeps newly typed multiline text expanded on blur when Auto-Expand Rows is checked', () => {
        cy.intercept('POST', '**/gradeable/grading_test/grading').as('saveGrade');
        cy.login('grader');
        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        verifyWebSocketStatus();

        cy.get('#expand-row-heights').should('be.visible');
        cy.get('#expand-row-heights').check();
        cy.get('#expand-row-heights').should('be.checked');

        cy.get('#cell-4-0-2').dblclick();
        cy.get('#cell-4-0-2').clear();
        cy.get('#cell-4-0-2').type('Line 1{enter}Line 2{enter}Line 3{enter}Line 4');
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.be.greaterThan(30);
        });

        cy.get('#cell-4-0-2').blur();
        cy.wait('@saveGrade');
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.be.greaterThan(30);
        });

        cy.reload();
        cy.get('#expand-row-heights').should('be.checked');
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.be.greaterThan(30);
        });

        cy.get('#expand-row-heights').uncheck();
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.equal(30);
        });
        cy.get('#cell-4-0-2').focus();
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.be.greaterThan(30);
        });
        cy.get('#cell-4-0-2').blur();
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.equal(30);
        });

        cy.get('#expand-row-heights').check();
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.be.greaterThan(30);
        });

        // Clear text cell and reset preference
        cy.get('#cell-4-0-2').dblclick();
        cy.get('#cell-4-0-2').clear();
        cy.get('#cell-4-0-2').blur();
        cy.wait('@saveGrade');
        cy.get('#cell-4-0-2').should(($el) => {
            expect(parseFloat($el.css('height'))).to.equal(30);
        });
        cy.get('#expand-row-heights').uncheck();
    });
});

describe('Test cases for hiding withdrawn students from limited access graders', () => {
    const withdrawnStudent = 'barteh';

    const setStudentRegistrationType = (registrationType) => {
        cy.intercept('GET', '**/user_information').as('getUserInfo');
        cy.login('instructor');
        cy.visit(['sample', 'users']);
        cy.wait('@getUserInfo');
        cy.get(`[data-testid="edit-student-${withdrawnStudent}-button"]`).click();
        cy.get('#registration_type').select(registrationType);
        cy.get('[data-testid="submit-user-form-button"]').click();
        cy.wait('@getUserInfo');
        cy.logout();
    };

    before(() => {
        setStudentRegistrationType('withdrawn');
    });

    after(() => {
        setStudentRegistrationType('graded');
    });

    it('hides withdrawn students from limited access grader on checkpoint and numeric grading pages', () => {
        cy.login('grader');
        cy.visit(['sample', 'gradeable', 'grading_lab', 'grading']);
        cy.get(`tr[data-user="${withdrawnStudent}"]`).should('not.exist');
        cy.get('[data-student="simple-grade-withdrawn"]').should('not.exist');

        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        cy.get(`tr[data-user="${withdrawnStudent}"]`).should('not.exist');
        cy.get('[data-student="simple-grade-withdrawn"]').should('not.exist');
    });

    it('still shows withdrawn students to instructor on checkpoint and numeric grading pages', () => {
        cy.login('instructor');
        cy.visit(['sample', 'gradeable', 'grading_lab', 'grading']);
        cy.get(`tr[data-user="${withdrawnStudent}"]`).should('have.attr', 'data-student', 'simple-grade-withdrawn');

        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        cy.get(`tr[data-user="${withdrawnStudent}"]`).should('have.attr', 'data-student', 'simple-grade-withdrawn');
    });
});
