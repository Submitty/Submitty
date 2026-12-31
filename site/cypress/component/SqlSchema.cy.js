import SqlSchema from '@/components/sql_toolbox/SqlSchema.vue';

const sampleSchema = [
    {
        name: 'electronic_gradeable_version',
        columns: [
            {
                name: 'g_id',
                type: 'character varying',
                foreign_keys: ['electronic_gradeable_data.g_id', 'gradeable.g_id'],
            },
            {
                name: 'user_id',
                type: 'character varying',
                foreign_keys: ['users.user_id'],
            },
            {
                name: 'notes',
                type: 'text',
                foreign_keys: [],
            },
        ],
    },
];

describe('SqlSchema', () => {
    it('renders foreign keys after column types when present', () => {
        cy.mount(SqlSchema, { props: { data: sampleSchema } });

        cy.get('#sql-database-schema').click();
        cy.contains('.sql-database-table', 'electronic_gradeable_version').click();

        cy.get('.sql-database-columns li').should('have.length', 3);
        cy.get('.sql-database-columns li').eq(0).should(
            'contain.text',
            'g_id - character varying (FK: electronic_gradeable_data.g_id, gradeable.g_id)',
        );
        cy.get('.sql-database-columns li').eq(1).should(
            'contain.text',
            'user_id - character varying (FK: users.user_id)',
        );
        cy.get('.sql-database-columns li').eq(2).invoke('text').then((text) => {
            expect(text.trim()).to.equal('notes - text');
        });
    });
});
