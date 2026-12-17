describe('Test that in the sample numeric grading test that', () => {
    beforeEach(() => {
        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        cy.login('ta');
    });

    it('double click can activate typing mode', () => {
        cy.get('#cell-1-0-0').dblclick();
        cy.get('input#cell-1-0-0[data-id="96"]').should('exist');
    });

    it('double click can simulate typing within a cell', () => {
        cy.get('#cell-1-0-0').dblclick();
        cy.get('#cell-1-0-0').type('2');
        cy.get('#cell-1-0-1').dblclick();
        cy.get('#cell-1-0-1').type('2.5');
        cy.get('#total-1-0').click();
        cy.get('#total-1-0').should('contain.text', '4.5');
    });
});

describe('Test that in typing mode', () => {
    before(() => {
        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        cy.login('ta');
        // reset values
        cy.get('#cell-1-0-0').clear();
        cy.get('#cell-1-0-0').type('4');
        cy.get('#cell-1-0-1').clear();
        cy.get('#cell-1-0-1').type('2');
        cy.get('#total-1-0').click();
        cy.logout();
    });

    it('arrow keys can move the cursor within the cell', () => {
        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        cy.login('ta');
        cy.get('#cell-1-0-0').dblclick();
        cy.get('#cell-1-0-0').type('{leftarrow}');
        cy.get('#cell-1-0-0').type('0');
        cy.get('#cell-1-0-1').dblclick();
        cy.get('#cell-1-0-1').type('{rightarrow}');
        cy.get('#cell-1-0-1').type('.5');
        cy.get('#total-1-0').click();
        cy.get('#total-1-0').should('contain.text', '6.5');
    });
});

describe('Test that in a text box', () => {
    beforeEach(() => {
        cy.visit(['sample', 'gradeable', 'grading_test', 'grading']);
        cy.login('ta');
    });

    it('arrow keys move the cursor until escape is pressed', () => {
        // Set the value without typing so nothing is saved
        cy.get('#cell-1-0-2').invoke('val', 'abc');
        cy.get('#cell-1-0-2').click();
        cy.get('#cell-1-0-2').type('{end}{leftarrow}');
        cy.get('#cell-1-0-2').should('have.focus');
        cy.get('#cell-1-0-2').should('have.prop', 'selectionStart', 2);
        cy.get('#cell-1-0-2').type('{home}{rightarrow}');
        cy.get('#cell-1-0-2').should('have.focus');
        cy.get('#cell-1-0-2').should('have.prop', 'selectionStart', 1);

        // First escape leaves typing mode, then arrows move between cells
        cy.get('#cell-1-0-2').type('{esc}');
        cy.get('#cell-1-0-2').should('have.focus');
        cy.get('#cell-1-0-2').type('{downarrow}');
        cy.get('#cell-1-1-2').should('have.focus');

        // Second escape leaves the text box
        cy.get('#cell-1-1-2').type('{esc}{esc}');
        cy.get('#cell-1-1-2').should('not.have.focus');
    });

    it('arrow keys pass through a text box until it is clicked', () => {
        cy.get('#cell-1-0-2').invoke('val', 'abc');
        cy.get('#cell-1-0-2').click();
        cy.get('#cell-1-0-2').type('{esc}');

        // Clicking the box again after escape goes back to typing mode
        cy.get('#cell-1-0-2').click();
        cy.get('#cell-1-0-2').type('{end}{leftarrow}');
        cy.get('#cell-1-0-2').should('have.focus');
        cy.get('#cell-1-0-2').should('have.prop', 'selectionStart', 2);

        // Moving into the box with arrow keys does not stop there
        cy.get('#cell-1-0-1').click();
        cy.get('#cell-1-0-1').type('{rightarrow}');
        cy.get('#cell-1-0-2').should('have.focus');
        cy.get('#cell-1-0-2').type('{downarrow}');
        cy.get('#cell-1-1-2').should('have.focus');
    });
});
