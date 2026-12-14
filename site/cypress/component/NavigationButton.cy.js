import NavigationButton from '../../vue/src/components/ta_grading/NavigationButton.vue';

const defaultProps = {
    onClick: () => {},
    visibleIcon: 'fa-expand',
    buttonId: 'fullscreen-btn',
    title: 'Toggle the full screen mode',
};

describe('NavigationButton', () => {
    describe('rendering', () => {
        it('renders the button with its id, title and visible icon', () => {
            cy.mount(NavigationButton, { props: defaultProps });

            cy.get('[data-testid="fullscreen-btn"]')
                .should('have.attr', 'id', 'fullscreen-btn')
                .and('have.attr', 'title', 'Toggle the full screen mode');
            cy.get('[data-testid="fullscreen-btn"] i').should('have.class', 'fa-expand');
        });

        it('sets data-href when optionalHref is given', () => {
            cy.mount(NavigationButton, {
                props: { ...defaultProps, optionalHref: '/courses/s26/sample/gradeable/hw1/grading' },
            });
            cy.get('[data-testid="fullscreen-btn"]')
                .should('have.attr', 'data-href', '/courses/s26/sample/gradeable/hw1/grading');
        });

        it('does not set data-href when optionalHref is missing', () => {
            cy.mount(NavigationButton, { props: defaultProps });
            cy.get('[data-testid="fullscreen-btn"]').should('not.have.attr', 'data-href');
        });

        it('sets the wrapper id and test id when given', () => {
            cy.mount(NavigationButton, {
                props: { ...defaultProps, optionalSpanid: 'fullscreen-btn-cont', optionalTestId: 'fullscreen-cont' },
            });
            cy.get('[data-testid="fullscreen-cont"]')
                .should('have.attr', 'id', 'fullscreen-btn-cont')
                .find('[data-testid="fullscreen-btn"]')
                .should('exist');
        });

        it('starts with the hidden icon when displayHidden is true', () => {
            cy.mount(NavigationButton, {
                props: { ...defaultProps, hiddenIcon: 'fa-compress', displayHidden: true },
            });
            cy.get('[data-testid="fullscreen-btn"] i')
                .should('have.class', 'fa-compress')
                .and('not.have.class', 'fa-expand');
        });
    });

    describe('click', () => {
        it('calls onClick when clicked', () => {
            const onClick = cy.stub().as('onClick');
            cy.mount(NavigationButton, { props: { ...defaultProps, onClick } });

            cy.get('[data-testid="fullscreen-btn"]').click();
            cy.get('@onClick').should('have.been.calledOnce');
        });

        it('swaps between the visible and hidden icon on each click', () => {
            cy.mount(NavigationButton, { props: { ...defaultProps, hiddenIcon: 'fa-compress' } });

            cy.get('[data-testid="fullscreen-btn"]').click();
            cy.get('[data-testid="fullscreen-btn"] i')
                .should('have.class', 'fa-compress')
                .and('not.have.class', 'fa-expand');
            cy.get('[data-testid="fullscreen-btn"]').click();
            cy.get('[data-testid="fullscreen-btn"] i')
                .should('have.class', 'fa-expand')
                .and('not.have.class', 'fa-compress');
        });

        it('keeps the visible icon when there is no hidden icon', () => {
            cy.mount(NavigationButton, { props: defaultProps });

            cy.get('[data-testid="fullscreen-btn"]').click();
            cy.get('[data-testid="fullscreen-btn"] i').should('have.class', 'fa-expand');
        });
    });
});
