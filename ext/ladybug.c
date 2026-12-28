/*
 * ladybug — module entry, handle objects and the ladybug_* function set.
 *
 * Handles are opaque final classes with no properties. Each child handle holds a zval reference
 * to its parent (connection -> database, statement and result -> connection), so a parent is not
 * closed while only a child is used.
 *
 * Handles can still be closed and freed in any order (explicit close, request shutdown and the
 * cycle collector), so the native resources live in a tree (ladybug_node) that destroys children
 * before parents. Every parent is checked before every call, so a use-after-close is an exception
 * rather than a segfault. A call that runs PHP code checks again afterwards, or holds the tree.
 */

#include "php_ladybug.h"
#include "php_ini.h"
#include "ext/standard/info.h"
#include "zend_exceptions.h"
#include "zend_interfaces.h"
#include "ext/date/php_date.h"
#include "ext/spl/spl_exceptions.h"
#include "ladybug_arginfo.h"

ZEND_DECLARE_MODULE_GLOBALS(ladybug)

zend_class_entry *ladybug_database_ce;
zend_class_entry *ladybug_connection_ce;
zend_class_entry *ladybug_statement_ce;
zend_class_entry *ladybug_result_ce;

zend_class_entry *ladybug_exception_ce;
zend_class_entry *ladybug_database_error_ce;
zend_class_entry *ladybug_query_error_ce;

static zend_object_handlers ladybug_database_handlers;
static zend_object_handlers ladybug_connection_handlers;
static zend_object_handlers ladybug_statement_handlers;
static zend_object_handlers ladybug_result_handlers;

/* -- native resources ---------------------------------------------------------------- */

static ladybug_node *ladybug_node_new(ladybug_node *parent, ladybug_node_kind kind)
{
    ladybug_node *node = ecalloc(1, sizeof(*node));

    node->kind = kind;
    node->handles = 1;
    node->parent = parent;
    if (parent != NULL) {
        node->next = parent->children;
        node->link = &parent->children;
        if (node->next != NULL) {
            node->next->link = &node->next;
        }
        parent->children = node;
    }

    return node;
}

static ladybug_node *ladybug_node_root(ladybug_node *node)
{
    while (node->parent != NULL) {
        node = node->parent;
    }

    return node;
}

/* True if the node or any of its parents is closed. */
static bool ladybug_node_is_closed(const ladybug_node *node)
{
    while (node != NULL && !node->closed) {
        node = node->parent;
    }

    return node != NULL;
}

static bool ladybug_node_is_unused(const ladybug_node *node)
{
    return node->destroyed && node->handles == 0 && node->children == NULL;
}

static void ladybug_node_free(ladybug_node *node)
{
    if (node->link != NULL) {
        *node->link = node->next;
        if (node->next != NULL) {
            node->next->link = node->link;
        }
    }
    efree(node);
}

/* Destroys what is closed in the subtree, children first, and frees the nodes nothing uses. */
static void ladybug_node_sweep(ladybug_node *node, bool doomed)
{
    ladybug_node *child = node->children;

    doomed = doomed || node->closed;
    while (child != NULL) {
        ladybug_node *next = child->next;

        ladybug_node_sweep(child, doomed);
        child = next;
    }

    if (doomed && !node->destroyed) {
        node->destroyed = true;
        switch (node->kind) {
            case LADYBUG_NODE_DATABASE:   lbug_database_destroy(&node->native.db); break;
            case LADYBUG_NODE_CONNECTION: lbug_connection_destroy(&node->native.conn); break;
            case LADYBUG_NODE_STATEMENT: lbug_prepared_statement_destroy(&node->native.stmt); break;
            case LADYBUG_NODE_RESULT:    lbug_query_result_destroy(&node->native.result); break;
        }
    }

    if (ladybug_node_is_unused(node)) {
        ladybug_node_free(node);
    }
}

/* Applies a change of `closed` or `handles` of one node. */
static void ladybug_node_update(ladybug_node *node)
{
    ladybug_node *root = ladybug_node_root(node);
    ladybug_node *parent = node->parent;

    if (root->busy > 0) {
        root->deferred = true;
        return;
    }

    ladybug_node_sweep(node, ladybug_node_is_closed(parent));

    /* The last child of a parent that has no handle left takes it along. */
    while (parent != NULL && ladybug_node_is_unused(parent)) {
        node = parent;
        parent = node->parent;
        ladybug_node_free(node);
    }
}

static void ladybug_node_close(ladybug_node *node)
{
    if (node != NULL && !node->closed) {
        node->closed = true;
        ladybug_node_update(node);
    }
}

/* A handle lets go of its node. */
static void ladybug_node_drop(ladybug_node *node)
{
    if (node != NULL && --node->handles == 0) {
        node->closed = true;
        ladybug_node_update(node);
    }
}

static void ladybug_node_unhold(ladybug_node *root)
{
    if (--root->busy == 0 && root->deferred) {
        root->deferred = false;
        /* The caller's handles keep the database node itself alive. */
        ladybug_node_sweep(root, false);
    }
}

/* -- object lifecycle ---------------------------------------------------------------- */

static zend_object *ladybug_database_create(zend_class_entry *ce)
{
    ladybug_database_object *object = zend_object_alloc(sizeof(ladybug_database_object), ce);

    zend_object_std_init(&object->std, ce);
    object_properties_init(&object->std, ce);
    object->std.handlers = &ladybug_database_handlers;
    object->node = NULL;

    return &object->std;
}

static void ladybug_database_free(zend_object *std)
{
    ladybug_database_object *object = LADYBUG_OBJ(ladybug_database_object, std);

    /* This object is freed only when no call can continue. A hold that is still here belongs to
     * a call that a fatal error abandoned, on the main stack or in a suspended Fiber. */
    if (object->node != NULL) {
        object->node->busy = 0;
        ladybug_node_drop(object->node);
        object->node = NULL;
    }
    zend_object_std_dtor(std);
}

static zend_object *ladybug_connection_create(zend_class_entry *ce)
{
    ladybug_connection_object *object = zend_object_alloc(sizeof(ladybug_connection_object), ce);

    zend_object_std_init(&object->std, ce);
    object_properties_init(&object->std, ce);
    object->std.handlers = &ladybug_connection_handlers;
    object->node = NULL;
    ZVAL_UNDEF(&object->database);

    return &object->std;
}

static void ladybug_connection_free(zend_object *std)
{
    ladybug_connection_object *object = LADYBUG_OBJ(ladybug_connection_object, std);

    ladybug_node_drop(object->node);
    object->node = NULL;
    if (!Z_ISUNDEF(object->database)) {
        zval_ptr_dtor(&object->database);
        ZVAL_UNDEF(&object->database);
    }
    zend_object_std_dtor(std);
}

static HashTable *ladybug_connection_gc(zend_object *std, zval **table, int *count)
{
    ladybug_connection_object *object = LADYBUG_OBJ(ladybug_connection_object, std);

    *table = &object->database;
    *count = Z_ISUNDEF(object->database) ? 0 : 1;

    return zend_std_get_properties(std);
}

static zend_object *ladybug_statement_create(zend_class_entry *ce)
{
    ladybug_statement_object *object = zend_object_alloc(sizeof(ladybug_statement_object), ce);

    zend_object_std_init(&object->std, ce);
    object_properties_init(&object->std, ce);
    object->std.handlers = &ladybug_statement_handlers;
    object->node = NULL;
    ZVAL_UNDEF(&object->connection);

    return &object->std;
}

static void ladybug_statement_free(zend_object *std)
{
    ladybug_statement_object *object = LADYBUG_OBJ(ladybug_statement_object, std);

    ladybug_node_drop(object->node);
    object->node = NULL;
    if (!Z_ISUNDEF(object->connection)) {
        zval_ptr_dtor(&object->connection);
        ZVAL_UNDEF(&object->connection);
    }
    zend_object_std_dtor(std);
}

static HashTable *ladybug_statement_gc(zend_object *std, zval **table, int *count)
{
    ladybug_statement_object *object = LADYBUG_OBJ(ladybug_statement_object, std);

    *table = &object->connection;
    *count = Z_ISUNDEF(object->connection) ? 0 : 1;

    return zend_std_get_properties(std);
}

static zend_object *ladybug_result_create(zend_class_entry *ce)
{
    ladybug_result_object *object = zend_object_alloc(sizeof(ladybug_result_object), ce);

    zend_object_std_init(&object->std, ce);
    object_properties_init(&object->std, ce);
    object->std.handlers = &ladybug_result_handlers;
    object->node = NULL;
    object->columns = 0;
    object->column_types = NULL;
    ZVAL_UNDEF(&object->connection);

    return &object->std;
}

static void ladybug_result_free(zend_object *std)
{
    ladybug_result_object *object = LADYBUG_OBJ(ladybug_result_object, std);

    ladybug_node_drop(object->node);
    object->node = NULL;
    if (object->column_types != NULL) {
        efree(object->column_types);
        object->column_types = NULL;
    }
    if (!Z_ISUNDEF(object->connection)) {
        zval_ptr_dtor(&object->connection);
        ZVAL_UNDEF(&object->connection);
    }
    zend_object_std_dtor(std);
}

static HashTable *ladybug_result_gc(zend_object *std, zval **table, int *count)
{
    ladybug_result_object *object = LADYBUG_OBJ(ladybug_result_object, std);

    *table = &object->connection;
    *count = Z_ISUNDEF(object->connection) ? 0 : 1;

    return zend_std_get_properties(std);
}

/* -- guards -------------------------------------------------------------------------- */

/* Exception code the PHP client maps to its ConnectionException (ExtConnector). */
#define LADYBUG_CODE_CONNECTION_CLOSED 1

static ladybug_database_object *ladybug_database_of(zval *zv)
{
    ladybug_database_object *object = LADYBUG_DATABASE_P(zv);

    if (object->node == NULL || object->node->closed) {
        ladybug_throw(ladybug_exception_ce, "This database handle is already closed.");
        return NULL;
    }

    return object;
}

static ladybug_connection_object *ladybug_connection_of(zval *zv)
{
    ladybug_connection_object *object = LADYBUG_CONNECTION_P(zv);

    if (object->node == NULL || object->node->closed) {
        ladybug_throw(ladybug_exception_ce, "This connection handle is already closed.");
        return NULL;
    }
    if (object->node->parent->closed) {
        ladybug_throw(
            ladybug_exception_ce,
            "This connection handle is unusable: the database it belongs to was closed."
        );
        return NULL;
    }

    return object;
}

/* For a statement or a result: throws if its connection or database was closed. */
static bool ladybug_parents_open(const ladybug_node *node, const char *handle)
{
    const char *reason = NULL;

    if (node->parent->closed) {
        reason = "its connection was closed";
    } else if (node->parent->parent->closed) {
        reason = "the database it belongs to was closed";
    }
    if (reason == NULL) {
        return true;
    }

    zend_throw_exception_ex(
        ladybug_exception_ce,
        LADYBUG_CODE_CONNECTION_CLOSED,
        "This %s handle is unusable: %s.",
        handle,
        reason
    );

    return false;
}

static ladybug_statement_object *ladybug_statement_of(zval *zv)
{
    ladybug_statement_object *object = LADYBUG_STATEMENT_P(zv);

    if (object->node == NULL || object->node->closed) {
        ladybug_throw(ladybug_exception_ce, "This statement handle is already closed.");
        return NULL;
    }

    return ladybug_parents_open(object->node, "statement") ? object : NULL;
}

static ladybug_result_object *ladybug_result_of(zval *zv)
{
    ladybug_result_object *object = LADYBUG_RESULT_P(zv);

    if (object->node == NULL) {
        ladybug_throw(ladybug_exception_ce, "This result handle is already closed.");
        return NULL;
    }

    /* Rows are read lazily, so the connection must still be alive. */
    return ladybug_parents_open(object->node, "result") ? object : NULL;
}

/* -- helpers ------------------------------------------------------------------------- */

/*
 * The type of every value of a column is the column's type, so it is read once here and not for
 * each value, as FfiConnector does. A type that cannot be read stays LBUG_ANY, which makes the
 * conversion ask each value.
 */
static lbug_data_type_id *ladybug_read_column_types(lbug_query_result *result, uint64_t columns)
{
    lbug_data_type_id *types = safe_emalloc((size_t) columns, sizeof(*types), 0);
    uint64_t index;

    for (index = 0; index < columns; ++index) {
        lbug_logical_type type;

        types[index] = LBUG_ANY;
        if (lbug_query_result_get_column_data_type(result, index, &type) == LbugSuccess) {
            types[index] = lbug_data_type_get_id(&type);
            lbug_data_type_destroy(&type);
        }
    }

    return types;
}

/*
 * Wraps a freshly produced lbug_query_result in a handle object, turning a failed result
 * into Ladybug\Ext\QueryError and freeing it before the throw. chain is NULL for the first
 * result of a query, else the node of the chain the result belongs to.
 */
static int ladybug_wrap_result(
    lbug_query_result result, ladybug_node *chain, zval *connection, zval *out
)
{
    ladybug_result_object *object;

    if (!lbug_query_result_is_success(&result)) {
        zend_string *message = ladybug_take_string(lbug_query_result_get_error_message(&result));

        lbug_query_result_destroy(&result);
        if (message != NULL) {
            zend_throw_exception(ladybug_query_error_ce, ZSTR_VAL(message), 0);
            zend_string_release(message);
        } else {
            zend_throw_exception(ladybug_query_error_ce, "Query failed.", 0);
        }

        return FAILURE;
    }

    object_init_ex(out, ladybug_result_ce);
    object = LADYBUG_RESULT_P(out);
    object->result = result;
    if (chain == NULL) {
        chain = ladybug_node_new(LADYBUG_CONNECTION_P(connection)->node, LADYBUG_NODE_RESULT);
        chain->native.result = result;
    } else {
        ++chain->handles;
    }
    object->node = chain;
    object->columns = lbug_query_result_get_num_columns(&object->result);
    object->column_types = ladybug_read_column_types(&object->result, object->columns);
    ZVAL_COPY(&object->connection, connection);

    return SUCCESS;
}

/* Throws the error for a value which cannot be bound. It names the type the way
 * get_debug_type() does, which is what the FFI connector's message uses. */
static void ladybug_throw_unsupported(zend_string *name, zval *value)
{
    const char *type;
    const char *resource_type = NULL;

    switch (Z_TYPE_P(value)) {
        case IS_ARRAY:  type = "array"; break;
        case IS_OBJECT: type = ZSTR_VAL(Z_OBJCE_P(value)->name); break;
        case IS_RESOURCE:
            /* A closed resource has no type name any more. */
            resource_type = zend_rsrc_list_get_rsrc_type(Z_RES_P(value));
            type = resource_type != NULL ? "resource" : "resource (closed)";
            break;
        default: type = "mixed"; break;
    }

    ladybug_throw(
        ladybug_query_error_ce,
        "Cannot bind $%s: %s%s%s%s is not supported. Use scalars, null, "
        "DateTimeInterface, DateInterval, Stringable, or pass a Cypher literal.",
        ZSTR_VAL(name),
        type,
        resource_type != NULL ? " (" : "",
        resource_type != NULL ? resource_type : "",
        resource_type != NULL ? ")" : ""
    );
}

/* Formats a DateTimeInterface the way the FFI connector binds it. */
static zend_string *ladybug_format_datetime(zval *value)
{
    zval format;
    zval formatted;
    zend_string *result = NULL;

    ZVAL_STRING(&format, "Y-m-d H:i:s.u");
    zend_call_method_with_1_params(
        Z_OBJ_P(value), Z_OBJCE_P(value), NULL, "format", &formatted, &format
    );
    zval_ptr_dtor(&format);

    if (!EG(exception) && Z_TYPE(formatted) == IS_STRING) {
        result = zend_string_copy(Z_STR(formatted));
    }
    zval_ptr_dtor(&formatted);

    return result;
}

/* Throws the library's TypeException, as the FFI connector does, for an interval. */
static void ladybug_throw_interval(zend_string *name, const char *reason)
{
    zend_string *class_name = zend_string_init(ZEND_STRL("Ladybug\\Exception\\TypeException"), 0);
    zend_class_entry *ce = zend_lookup_class(class_name);

    zend_string_release(class_name);
    /* An autoloader may have thrown. */
    if (!EG(exception)) {
        ladybug_throw(
            ce != NULL ? ce : ladybug_exception_ce, "Cannot bind $%s: %s", ZSTR_VAL(name), reason
        );
    }
}

/*
 * Turns a DateInterval into months, days and microseconds, each with the sign of invert. days,
 * the total that diff() adds, is not used: y, m and d hold the value. The fields are read from
 * timelib, so a subclass cannot answer for them.
 */
static int ladybug_read_interval(zend_string *name, zval *value, lbug_interval_t *out)
{
    const php_interval_obj *object = php_interval_obj_from_obj(Z_OBJ_P(value));
    const timelib_rel_time *diff;
    int64_t sign;
    int64_t months;
    int64_t days;
    int64_t hours;
    int64_t minutes;
    int64_t micros;

    if (!object->initialized) {
        ladybug_throw_interval(name, "the DateInterval is not initialised by its constructor.");
        return FAILURE;
    }
    if (object->from_string) {
        ladybug_throw_interval(name, "a DateInterval from createFromDateString() has no fields.");
        return FAILURE;
    }

    diff = object->diff;
    sign = diff->invert ? -1 : 1;

    if (__builtin_mul_overflow(diff->y, 12, &months) ||
        __builtin_add_overflow(months, diff->m, &months) ||
        __builtin_mul_overflow(months, sign, &months) || months < INT32_MIN || months > INT32_MAX ||
        __builtin_mul_overflow(diff->d, sign, &days) || days < INT32_MIN || days > INT32_MAX ||
        __builtin_mul_overflow(diff->h, 3600, &hours) ||
        __builtin_mul_overflow(diff->i, 60, &minutes) ||
        __builtin_add_overflow(hours, minutes, &micros) ||
        __builtin_add_overflow(micros, diff->s, &micros) ||
        __builtin_mul_overflow(micros, 1000000, &micros) ||
        __builtin_add_overflow(micros, diff->us, &micros) ||
        __builtin_mul_overflow(micros, sign, &micros)) {
        ladybug_throw_interval(name, "the DateInterval is out of the range of INTERVAL.");
        return FAILURE;
    }

    out->months = (int32_t) months;
    out->days = (int32_t) days;
    out->micros = micros;

    return SUCCESS;
}

static int ladybug_bind_parameter(zval *connection, zval *statement, zend_string *name, zval *value)
{
    lbug_prepared_statement *stmt = &LADYBUG_STATEMENT_P(statement)->node->native.stmt;
    lbug_state state;

    switch (Z_TYPE_P(value)) {
        case IS_NULL: {
            /* There is no bind_null; build a NULL value and bind that. Note that
             * lbug_value_create_null() returns an owned pointer rather than filling an out
             * parameter, unlike every other constructor in the header. */
            lbug_value *null_value = lbug_value_create_null();

            state = lbug_prepared_statement_bind_value(stmt, ZSTR_VAL(name), null_value);
            lbug_value_destroy(null_value);
            break;
        }
        case IS_TRUE: state = lbug_prepared_statement_bind_bool(stmt, ZSTR_VAL(name), true); break;
        case IS_FALSE:
            state = lbug_prepared_statement_bind_bool(stmt, ZSTR_VAL(name), false);
            break;
        case IS_LONG:
            state =
                lbug_prepared_statement_bind_int64(stmt, ZSTR_VAL(name), (int64_t) Z_LVAL_P(value));
            break;
        case IS_DOUBLE:
            state = lbug_prepared_statement_bind_double(stmt, ZSTR_VAL(name), Z_DVAL_P(value));
            break;
        case IS_STRING:
            state = lbug_prepared_statement_bind_string(stmt, ZSTR_VAL(name), Z_STRVAL_P(value));
            break;
        case IS_OBJECT: {
            zend_string *text = NULL;

            /* Before Stringable: an interval that is also Stringable is bound as an interval. */
            if (instanceof_function(Z_OBJCE_P(value), php_date_get_interval_ce())) {
                lbug_interval_t interval;

                if (ladybug_read_interval(name, value, &interval) != SUCCESS) {
                    return FAILURE;
                }
                state = lbug_prepared_statement_bind_interval(stmt, ZSTR_VAL(name), interval);
                break;
            }
            /* DateTimeInterface first: it is not Stringable, and formatting it the same way
             * the FFI connector does keeps the two backends interchangeable. */
            if (instanceof_function(Z_OBJCE_P(value), php_date_get_interface_ce())) {
                text = ladybug_format_datetime(value);
            } else if (instanceof_function(Z_OBJCE_P(value), zend_ce_stringable)) {
                text = zval_get_string(value);
            }
            if (text == NULL) {
                if (!EG(exception)) {
                    ladybug_throw_unsupported(name, value);
                }
                return FAILURE;
            }
            /* __toString() that throws or exits still gives a string, an empty one. */
            if (EG(exception)) {
                zend_string_release(text);
                return FAILURE;
            }
            /* format() and __toString() are userland: they may have closed a handle. */
            if (ladybug_statement_of(statement) == NULL ||
                ladybug_connection_of(connection) == NULL) {
                zend_string_release(text);
                return FAILURE;
            }
            state = lbug_prepared_statement_bind_string(stmt, ZSTR_VAL(name), ZSTR_VAL(text));
            zend_string_release(text);
            break;
        }
        default: ladybug_throw_unsupported(name, value); return FAILURE;
    }

    if (state != LbugSuccess) {
        ladybug_throw(
            ladybug_query_error_ce,
            "Could not bind parameter $%s. Is it declared in the query?",
            ZSTR_VAL(name)
        );
        return FAILURE;
    }

    return SUCCESS;
}

/*
 * Reads a size or count of the system config. liblbug takes these as uint64_t, so a negative
 * number would wrap to a huge one, which can stop the process.
 */
static bool ladybug_read_unsigned(zend_string *key, zval *value, uint64_t *out)
{
    zend_long number;

    ZVAL_DEREF(value);
    /* Before the conversion: a float below ZEND_LONG_MIN can wrap to a positive integer. */
    if (Z_TYPE_P(value) == IS_DOUBLE && Z_DVAL_P(value) <= -1.0) {
        ladybug_throw(
            ladybug_exception_ce,
            "The config value \"%s\" cannot be negative, got %g.",
            ZSTR_VAL(key),
            Z_DVAL_P(value)
        );
        return false;
    }

    number = zval_get_long(value);
    if (number < 0) {
        ladybug_throw(
            ladybug_exception_ce,
            "The config value \"%s\" cannot be negative, got " ZEND_LONG_FMT ".",
            ZSTR_VAL(key),
            number
        );
        return false;
    }
    *out = (uint64_t) number;

    return true;
}

/* -- functions ----------------------------------------------------------------------- */

ZEND_FUNCTION(ladybug_abi_version)
{
    ZEND_PARSE_PARAMETERS_NONE();

    RETURN_LONG(LADYBUG_ABI_VERSION);
}

ZEND_FUNCTION(ladybug_version)
{
    ZEND_PARSE_PARAMETERS_NONE();

    zend_string *version = ladybug_take_string(lbug_get_version());

    if (version == NULL) {
        RETURN_EMPTY_STRING();
    }
    RETURN_STR(version);
}

ZEND_FUNCTION(ladybug_database_open)
{
    zend_string *path;
    HashTable *config = NULL;
    lbug_system_config system_config;
    ladybug_database_object *object;
    lbug_database db;
    zend_string *key;
    zval *value;

    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_STR(path)
        Z_PARAM_OPTIONAL
        Z_PARAM_ARRAY_HT(config)
    ZEND_PARSE_PARAMETERS_END();

    system_config = lbug_default_system_config();

    if (config != NULL) {
        /* NOLINTNEXTLINE(clang-analyzer-security.ArrayBound): PHP macro steps over Bucket[], in bounds. */
        ZEND_HASH_FOREACH_STR_KEY_VAL(config, key, value) {
            if (key == NULL) {
                continue;
            }
            if (zend_string_equals_literal(key, "bufferPoolSize")) {
                if (!ladybug_read_unsigned(key, value, &system_config.buffer_pool_size)) {
                    RETURN_THROWS();
                }
            } else if (zend_string_equals_literal(key, "maxThreads")) {
                if (!ladybug_read_unsigned(key, value, &system_config.max_num_threads)) {
                    RETURN_THROWS();
                }
            } else if (zend_string_equals_literal(key, "compression")) {
                system_config.enable_compression = zend_is_true(value);
            } else if (zend_string_equals_literal(key, "readOnly")) {
                system_config.read_only = zend_is_true(value);
            } else if (zend_string_equals_literal(key, "maxDbSize")) {
                if (!ladybug_read_unsigned(key, value, &system_config.max_db_size)) {
                    RETURN_THROWS();
                }
            } else if (zend_string_equals_literal(key, "autoCheckpoint")) {
                system_config.auto_checkpoint = zend_is_true(value);
            } else if (zend_string_equals_literal(key, "checkpointThreshold")) {
                if (!ladybug_read_unsigned(key, value, &system_config.checkpoint_threshold)) {
                    RETURN_THROWS();
                }
            } else if (zend_string_equals_literal(key, "enableMultiWrites")) {
                system_config.enable_multi_writes = zend_is_true(value);
            } else {
                ladybug_throw(
                    ladybug_exception_ce, "Unknown configuration key \"%s\".", ZSTR_VAL(key)
                );
                RETURN_THROWS();
            }
        }
        ZEND_HASH_FOREACH_END();
    }

    if (lbug_database_init(ZSTR_VAL(path), system_config, &db) != LbugSuccess) {
        zend_string *reason = ladybug_take_string(lbug_get_last_error());

        /* Only the reason: ExtConnector adds it to its own message. */
        ladybug_throw(
            ladybug_database_error_ce, "%s", reason != NULL ? ZSTR_VAL(reason) : "unknown"
        );
        if (reason != NULL) {
            zend_string_release(reason);
        }
        RETURN_THROWS();
    }

    object_init_ex(return_value, ladybug_database_ce);
    object = LADYBUG_DATABASE_P(return_value);
    object->node = ladybug_node_new(NULL, LADYBUG_NODE_DATABASE);
    object->node->native.db = db;
}

ZEND_FUNCTION(ladybug_database_close)
{
    zval *database;
    ladybug_database_object *object;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(database, ladybug_database_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = LADYBUG_DATABASE_P(database);
    ladybug_node_close(object->node);
}

ZEND_FUNCTION(ladybug_connect)
{
    zval *database;
    ladybug_database_object *db;
    ladybug_connection_object *object;
    lbug_connection conn;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(database, ladybug_database_ce)
    ZEND_PARSE_PARAMETERS_END();

    db = ladybug_database_of(database);
    if (db == NULL) {
        RETURN_THROWS();
    }

    if (lbug_connection_init(&db->node->native.db, &conn) != LbugSuccess) {
        ladybug_throw(ladybug_database_error_ce, "liblbug could not open a connection.");
        RETURN_THROWS();
    }

    object_init_ex(return_value, ladybug_connection_ce);
    object = LADYBUG_CONNECTION_P(return_value);
    object->node = ladybug_node_new(db->node, LADYBUG_NODE_CONNECTION);
    object->node->native.conn = conn;
    ZVAL_COPY(&object->database, database);
}

ZEND_FUNCTION(ladybug_connection_close)
{
    zval *connection;
    ladybug_connection_object *object;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(connection, ladybug_connection_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = LADYBUG_CONNECTION_P(connection);
    ladybug_node_close(object->node);
}

ZEND_FUNCTION(ladybug_connection_set_max_threads)
{
    zval *connection;
    zend_long threads;
    ladybug_connection_object *object;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_OBJECT_OF_CLASS(connection, ladybug_connection_ce)
        Z_PARAM_LONG(threads)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_connection_of(connection);
    if (object == NULL) {
        RETURN_THROWS();
    }
    if (threads < 0) {
        ladybug_throw(
            ladybug_exception_ce,
            "The thread count cannot be negative, got %" PRId64 ".",
            (int64_t) threads
        );
        RETURN_THROWS();
    }
    if (lbug_connection_set_max_num_thread_for_exec(
            &object->node->native.conn, (uint64_t) threads
        ) != LbugSuccess) {
        ladybug_throw(
            ladybug_exception_ce,
            "Could not set the thread count to %" PRId64 ".",
            (int64_t) threads
        );
        RETURN_THROWS();
    }
}

ZEND_FUNCTION(ladybug_connection_set_query_timeout)
{
    zval *connection;
    zend_long timeout;
    ladybug_connection_object *object;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_OBJECT_OF_CLASS(connection, ladybug_connection_ce)
        Z_PARAM_LONG(timeout)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_connection_of(connection);
    if (object == NULL) {
        RETURN_THROWS();
    }
    if (timeout < 0) {
        ladybug_throw(
            ladybug_exception_ce,
            "The query timeout cannot be negative, got %" PRId64 ".",
            (int64_t) timeout
        );
        RETURN_THROWS();
    }
    if (lbug_connection_set_query_timeout(&object->node->native.conn, (uint64_t) timeout) !=
        LbugSuccess) {
        ladybug_throw(
            ladybug_exception_ce,
            "Could not set the query timeout to %" PRId64 " ms.",
            (int64_t) timeout
        );
        RETURN_THROWS();
    }
}

ZEND_FUNCTION(ladybug_connection_interrupt)
{
    zval *connection;
    ladybug_connection_object *object;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(connection, ladybug_connection_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_connection_of(connection);
    if (object == NULL) {
        RETURN_THROWS();
    }
    lbug_connection_interrupt(&object->node->native.conn);
}

ZEND_FUNCTION(ladybug_query)
{
    zval *connection;
    zend_string *cypher;
    ladybug_connection_object *object;
    lbug_query_result result;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_OBJECT_OF_CLASS(connection, ladybug_connection_ce)
        Z_PARAM_STR(cypher)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_connection_of(connection);
    if (object == NULL) {
        RETURN_THROWS();
    }

    lbug_connection_query(&object->node->native.conn, ZSTR_VAL(cypher), &result);
    if (ladybug_wrap_result(result, NULL, connection, return_value) != SUCCESS) {
        RETURN_THROWS();
    }
}

ZEND_FUNCTION(ladybug_prepare)
{
    zval *connection;
    zend_string *cypher;
    ladybug_connection_object *object;
    ladybug_statement_object *statement;
    lbug_prepared_statement stmt;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_OBJECT_OF_CLASS(connection, ladybug_connection_ce)
        Z_PARAM_STR(cypher)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_connection_of(connection);
    if (object == NULL) {
        RETURN_THROWS();
    }

    lbug_connection_prepare(&object->node->native.conn, ZSTR_VAL(cypher), &stmt);
    if (!lbug_prepared_statement_is_success(&stmt)) {
        zend_string *message =
            ladybug_take_string(lbug_prepared_statement_get_error_message(&stmt));

        lbug_prepared_statement_destroy(&stmt);

        if (message != NULL) {
            zend_throw_exception(ladybug_query_error_ce, ZSTR_VAL(message), 0);
            zend_string_release(message);
        } else {
            zend_throw_exception(ladybug_query_error_ce, "Failed to prepare the statement.", 0);
        }
        RETURN_THROWS();
    }

    object_init_ex(return_value, ladybug_statement_ce);
    statement = LADYBUG_STATEMENT_P(return_value);
    statement->node = ladybug_node_new(object->node, LADYBUG_NODE_STATEMENT);
    statement->node->native.stmt = stmt;
    ZVAL_COPY(&statement->connection, connection);
}

ZEND_FUNCTION(ladybug_execute)
{
    zval *connection;
    zval *statement;
    HashTable *parameters = NULL;
    ladybug_connection_object *connection_object;
    ladybug_statement_object *statement_object;
    lbug_query_result result;
    zend_string *key;
    zend_ulong index;
    zval *value;

    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_OBJECT_OF_CLASS(connection, ladybug_connection_ce)
        Z_PARAM_OBJECT_OF_CLASS(statement, ladybug_statement_ce)
        Z_PARAM_OPTIONAL
        Z_PARAM_ARRAY_HT(parameters)
    ZEND_PARSE_PARAMETERS_END();

    connection_object = ladybug_connection_of(connection);
    if (connection_object == NULL) {
        RETURN_THROWS();
    }
    statement_object = ladybug_statement_of(statement);
    if (statement_object == NULL) {
        RETURN_THROWS();
    }

    if (parameters != NULL) {
        bool bind_failed = false;

        /* NOLINTNEXTLINE(clang-analyzer-security.ArrayBound): PHP macro steps over Bucket[], in bounds. */
        ZEND_HASH_FOREACH_KEY_VAL(parameters, index, key, value) {
            /* $0 and $1 are valid Cypher names, and PHP turns the key '1' into the integer 1,
             * so an integer key is bound as its decimal name. */
            zend_string *name =
                key != NULL ? zend_string_copy(key) : zend_long_to_str((zend_long) index);

            /* A value can be a reference, for example after a foreach by reference. format()
             * may change that variable, so the value is held here while it is bound. */
            zval held;

            ZVAL_COPY_DEREF(&held, value);
            bind_failed = ladybug_bind_parameter(connection, statement, name, &held) != SUCCESS;
            zend_string_release(name);
            zval_ptr_dtor(&held);
            /* That may have run a destructor, which may throw or close a handle. */
            if (!bind_failed) {
                bind_failed = EG(exception) || ladybug_statement_of(statement) == NULL ||
                              ladybug_connection_of(connection) == NULL;
            }
            if (bind_failed) {
                break;
            }
        }
        ZEND_HASH_FOREACH_END();

        if (bind_failed) {
            RETURN_THROWS();
        }
    }

    lbug_connection_execute(
        &connection_object->node->native.conn, &statement_object->node->native.stmt, &result
    );
    if (ladybug_wrap_result(result, NULL, connection, return_value) != SUCCESS) {
        RETURN_THROWS();
    }
}

ZEND_FUNCTION(ladybug_statement_close)
{
    zval *statement;
    ladybug_statement_object *object;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(statement, ladybug_statement_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = LADYBUG_STATEMENT_P(statement);
    ladybug_node_close(object->node);
}

ZEND_FUNCTION(ladybug_result_column_names)
{
    zval *result;
    ladybug_result_object *object;
    uint64_t index;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_result_of(result);
    if (object == NULL) {
        RETURN_THROWS();
    }

    array_init_size(return_value, (uint32_t) object->columns);
    for (index = 0; index < object->columns; ++index) {
        char *owned = NULL;
        zend_string *name;

        if (lbug_query_result_get_column_name(&object->result, index, &owned) != LbugSuccess) {
            add_next_index_str(return_value, strpprintf(0, "column_%" PRIu64, index));
            continue;
        }
        name = ladybug_take_string(owned);
        if (name == NULL) {
            add_next_index_str(return_value, strpprintf(0, "column_%" PRIu64, index));
            continue;
        }
        add_next_index_str(return_value, name);
    }
}

ZEND_FUNCTION(ladybug_result_column_types)
{
    zval *result;
    ladybug_result_object *object;
    uint64_t index;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_result_of(result);
    if (object == NULL) {
        RETURN_THROWS();
    }

    array_init_size(return_value, (uint32_t) object->columns);
    for (index = 0; index < object->columns; ++index) {
        lbug_logical_type type;

        if (lbug_query_result_get_column_data_type(&object->result, index, &type) != LbugSuccess) {
            zval_ptr_dtor(return_value);
            ZVAL_UNDEF(return_value);
            ladybug_throw(
                ladybug_exception_ce, "Could not read the type of column %" PRIu64 ".", index
            );
            RETURN_THROWS();
        }
        add_next_index_long(return_value, (zend_long) lbug_data_type_get_id(&type));
        lbug_data_type_destroy(&type);
    }
}

ZEND_FUNCTION(ladybug_result_row_count)
{
    zval *result;
    ladybug_result_object *object;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_result_of(result);
    if (object == NULL) {
        RETURN_THROWS();
    }

    RETURN_LONG((zend_long) lbug_query_result_get_num_tuples(&object->result));
}

/* Reads the next row into return_value. */
static void ladybug_fetch_row(ladybug_result_object *object, zval *return_value)
{
    lbug_flat_tuple tuple;
    uint64_t index;

    if (!lbug_query_result_has_next(&object->result)) {
        ZVAL_NULL(return_value);
        return;
    }
    if (lbug_query_result_get_next(&object->result, &tuple) != LbugSuccess) {
        ladybug_throw(ladybug_query_error_ce, "Failed to read the next row from the query result.");
        return;
    }

    array_init_size(return_value, (uint32_t) object->columns);
    for (index = 0; index < object->columns; ++index) {
        lbug_value value;
        zval converted;

        if (lbug_flat_tuple_get_value(&tuple, index, &value) != LbugSuccess) {
            lbug_flat_tuple_destroy(&tuple);
            zval_ptr_dtor(return_value);
            ZVAL_UNDEF(return_value);
            ladybug_throw(
                ladybug_query_error_ce,
                "Could not read column %" PRIu64 " of the current row.",
                index
            );
            return;
        }
        if (ladybug_typed_value_to_zval(&value, object->column_types[index], &converted) !=
            SUCCESS) {
            lbug_value_destroy(&value);
            lbug_flat_tuple_destroy(&tuple);
            /* Without the reset, return_value still points at the array just freed and the
             * engine frees it again — reported as "zend_mm_heap corrupted", far from here. */
            zval_ptr_dtor(return_value);
            ZVAL_UNDEF(return_value);
            return;
        }
        lbug_value_destroy(&value);
        add_next_index_zval(return_value, &converted);
    }

    lbug_flat_tuple_destroy(&tuple);
}

ZEND_FUNCTION(ladybug_result_fetch)
{
    zval *result;
    ladybug_result_object *object;
    ladybug_node *root;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_result_of(result);
    if (object == NULL) {
        RETURN_THROWS();
    }

    /* Converting a value can run PHP code (an autoloader, an error handler, a destructor) that
     * closes handles, so the database is held until the row is read. A fatal error longjmps past
     * the release: ladybug_database_free() drops the hold. No zend_try here, its setjmp costs
     * about 30 % of a fetch on Linux. */
    root = object->node->parent->parent;
    ++root->busy;
    ladybug_fetch_row(object, return_value);
    ladybug_node_unhold(root);
}

ZEND_FUNCTION(ladybug_result_rewind)
{
    zval *result;
    ladybug_result_object *object;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_result_of(result);
    if (object == NULL) {
        RETURN_THROWS();
    }
    lbug_query_result_reset_iterator(&object->result);
}

ZEND_FUNCTION(ladybug_result_next_set)
{
    zval *result;
    ladybug_result_object *object;
    lbug_query_result next;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_result_of(result);
    if (object == NULL) {
        RETURN_THROWS();
    }

    if (!lbug_query_result_has_next_query_result(&object->result)) {
        RETURN_NULL();
    }
    if (lbug_query_result_get_next_query_result(&object->result, &next) != LbugSuccess) {
        ladybug_throw(
            ladybug_query_error_ce, "Failed to advance to the next result in the statement chain."
        );
        RETURN_THROWS();
    }
    if (ladybug_wrap_result(next, object->node, &object->connection, return_value) != SUCCESS) {
        RETURN_THROWS();
    }
}

ZEND_FUNCTION(ladybug_result_summary)
{
    zval *result;
    ladybug_result_object *object;
    lbug_query_summary summary;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = ladybug_result_of(result);
    if (object == NULL) {
        RETURN_THROWS();
    }

    array_init_size(return_value, 2);
    if (lbug_query_result_get_query_summary(&object->result, &summary) != LbugSuccess) {
        add_assoc_double(return_value, "compilingTimeMs", 0.0);
        add_assoc_double(return_value, "executionTimeMs", 0.0);
        return;
    }
    add_assoc_double(
        return_value, "compilingTimeMs", lbug_query_summary_get_compiling_time(&summary)
    );
    add_assoc_double(
        return_value, "executionTimeMs", lbug_query_summary_get_execution_time(&summary)
    );
    lbug_query_summary_destroy(&summary);
}

ZEND_FUNCTION(ladybug_result_close)
{
    zval *result;
    ladybug_result_object *object;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJECT_OF_CLASS(result, ladybug_result_ce)
    ZEND_PARSE_PARAMETERS_END();

    object = LADYBUG_RESULT_P(result);
    ladybug_node_drop(object->node);
    object->node = NULL;
}

/* -- registration -------------------------------------------------------------------- */

static zend_class_entry *ladybug_register_handle_class(
    const char *name,
    zend_object *(*create)(zend_class_entry *),
    void (*free_obj)(zend_object *),
    HashTable *(*get_gc)(zend_object *, zval **, int *),
    size_t std_offset,
    zend_object_handlers *handlers
)
{
    zend_class_entry ce;
    zend_class_entry *registered;

    INIT_CLASS_ENTRY_EX(ce, name, strlen(name), NULL);
    registered = zend_register_internal_class(&ce);
    registered->ce_flags |=
        ZEND_ACC_FINAL | ZEND_ACC_NO_DYNAMIC_PROPERTIES | ZEND_ACC_NOT_SERIALIZABLE;
    registered->create_object = create;

    memcpy(handlers, &std_object_handlers, sizeof(zend_object_handlers));
    handlers->offset = (int) std_offset;
    handlers->free_obj = free_obj;
    handlers->clone_obj = NULL; /* a handle cannot be duplicated */
    if (get_gc != NULL) {
        handlers->get_gc = get_gc;
    }

    return registered;
}

/* -- liblbug compatibility ----------------------------------------------------------- */

/* Copies the leading major.minor of a version string ("0.19.1" -> "0.19", "0.20.0-rc.1"
 * -> "0.20"). Returns the length written, or 0 if there is no such prefix. */
static size_t ladybug_version_series(const char *version, char *out, size_t out_size)
{
    size_t len = 0;
    int dots = 0;
    const char *p;

    if (version == NULL) {
        return 0;
    }

    for (p = version; *p != '\0' && len + 1 < out_size; ++p) {
        if (*p == '.') {
            if (++dots == 2) {
                break;
            }
        } else if (*p < '0' || *p > '9') {
            break;
        }
        out[len++] = *p;
    }

    out[len] = '\0';

    return dots >= 1 ? len : 0;
}

static bool ladybug_liblbug_supported(const char *runtime)
{
    char series[16];
    const char *list = LADYBUG_LIBLBUG_SERIES;
    size_t len = ladybug_version_series(runtime, series, sizeof(series));

    if (len == 0) {
        return false;
    }

    while (*list != '\0') {
        const char *comma = strchr(list, ',');
        size_t n = comma != NULL ? (size_t) (comma - list) : strlen(list);

        if (n == len && strncmp(list, series, n) == 0) {
            return true;
        }

        if (comma == NULL) {
            break;
        }
        list = comma + 1;
    }

    return false;
}

static bool ladybug_version_check_overridden(void)
{
    const char *value = getenv(LADYBUG_ALLOW_ANY_LIBRARY_ENV);

    return value != NULL && value[0] != '\0' && strcmp(value, "0") != 0;
}

PHP_MINIT_FUNCTION(ladybug)
{
    zend_class_entry ce;
    char *liblbug_version = lbug_get_version();

    /* Before any class is registered: a layout mismatch is silent data corruption, so the
     * only safe outcome is for the module not to load at all. */
    if (!ladybug_liblbug_supported(liblbug_version)) {
        bool overridden = ladybug_version_check_overridden();

        zend_error(
            E_CORE_WARNING,
            "ladybug: %s%sliblbug %s is not supported by this extension, which needs %s.x "
            "(built against %s). liblbug changes struct layouts between minor releases, so "
            "continuing would risk wrong results or a crash rather than an error. Rebuild "
            "the extension against a supported liblbug%s.",
            overridden ? LADYBUG_ALLOW_ANY_LIBRARY_ENV : "",
            overridden ? " is in effect, the version check is overridden: " : "",
            liblbug_version != NULL ? liblbug_version : "(unreadable)",
            LADYBUG_LIBLBUG_SERIES,
            LADYBUG_LIBLBUG_VERIFIED,
            overridden ? ""
                       : ", or set " LADYBUG_ALLOW_ANY_LIBRARY_ENV
                         "=1 to load anyway at your own risk"
        );

        if (!overridden) {
            lbug_destroy_string(liblbug_version);
            return FAILURE;
        }
    }
    lbug_destroy_string(liblbug_version);

    ladybug_database_ce = ladybug_register_handle_class(
        LADYBUG_DATABASE_CLASS,
        ladybug_database_create,
        ladybug_database_free,
        NULL,
        offsetof(ladybug_database_object, std),
        &ladybug_database_handlers
    );
    ladybug_connection_ce = ladybug_register_handle_class(
        LADYBUG_CONNECTION_CLASS,
        ladybug_connection_create,
        ladybug_connection_free,
        ladybug_connection_gc,
        offsetof(ladybug_connection_object, std),
        &ladybug_connection_handlers
    );
    ladybug_statement_ce = ladybug_register_handle_class(
        LADYBUG_STATEMENT_CLASS,
        ladybug_statement_create,
        ladybug_statement_free,
        ladybug_statement_gc,
        offsetof(ladybug_statement_object, std),
        &ladybug_statement_handlers
    );
    ladybug_result_ce = ladybug_register_handle_class(
        LADYBUG_RESULT_CLASS,
        ladybug_result_create,
        ladybug_result_free,
        ladybug_result_gc,
        offsetof(ladybug_result_object, std),
        &ladybug_result_handlers
    );

    /* Exceptions live in the extension's own namespace: the C code stays independent of
     * the Composer package, and ExtConnector rewraps these into Ladybug\Exception\*. */
    /* RuntimeException, matching the library's own exceptions, so a caller who ignores
     * the adapter still catches something conventional. */
    INIT_CLASS_ENTRY(ce, "Ladybug\\Ext\\Exception", NULL);
    ladybug_exception_ce = zend_register_internal_class_ex(&ce, spl_ce_RuntimeException);

    INIT_CLASS_ENTRY(ce, "Ladybug\\Ext\\DatabaseError", NULL);
    ladybug_database_error_ce = zend_register_internal_class_ex(&ce, ladybug_exception_ce);

    INIT_CLASS_ENTRY(ce, "Ladybug\\Ext\\QueryError", NULL);
    ladybug_query_error_ce = zend_register_internal_class_ex(&ce, ladybug_exception_ce);

    return SUCCESS;
}

static void ladybug_globals_ctor(zend_ladybug_globals *globals)
{
    memset(globals, 0, sizeof(*globals));
}

PHP_RSHUTDOWN_FUNCTION(ladybug)
{
    zval_ptr_dtor(&LADYBUG_G(utc_epoch));
    ZVAL_UNDEF(&LADYBUG_G(utc_epoch));

    return SUCCESS;
}

/*
 * Forgets what one request cached. This runs after the last userland code of the request, unlike
 * RINIT and RSHUTDOWN: ext/session calls userland code in both of its own, before and after ours.
 * No destructor call for utc_epoch: the engine has already freed the object.
 */
static ZEND_MODULE_POST_ZEND_DEACTIVATE_D(ladybug)
{
    /* Userland class entries come from the autoloader and are only valid for one request. */
    LADYBUG_G(internal_id_ce) = NULL;
    LADYBUG_G(node_ce) = NULL;
    LADYBUG_G(rel_ce) = NULL;
    LADYBUG_G(path_ce) = NULL;
    LADYBUG_G(datetime_ce) = NULL;
    ZVAL_UNDEF(&LADYBUG_G(utc_epoch));

    return SUCCESS;
}

PHP_MINFO_FUNCTION(ladybug)
{
    php_info_print_table_start();
    php_info_print_table_row(2, "ladybug support", "enabled");
    php_info_print_table_row(2, "extension version", PHP_LADYBUG_VERSION);
    php_info_print_table_row(2, "ABI version", ZEND_TOSTR(LADYBUG_ABI_VERSION));
    {
        char *version = lbug_get_version();

        php_info_print_table_row(2, "liblbug version", version != NULL ? version : "(unreadable)");
        lbug_destroy_string(version);
    }
    php_info_print_table_row(2, "liblbug built against", LADYBUG_LIBLBUG_VERIFIED);
    php_info_print_table_row(2, "liblbug supported series", LADYBUG_LIBLBUG_SERIES ".x");
    {
        char storage[32];
        snprintf(storage, sizeof(storage), "%llu", (unsigned long long) lbug_get_storage_version());
        php_info_print_table_row(2, "liblbug storage version", storage);
    }
#ifdef LADYBUG_STATIC_LIBLBUG
    php_info_print_table_row(2, "liblbug linkage", "static");
#else
    php_info_print_table_row(2, "liblbug linkage", "shared");
#endif
    php_info_print_table_end();
}

zend_module_entry ladybug_module_entry = {
    STANDARD_MODULE_HEADER,
    PHP_LADYBUG_NAME,
    ladybug_functions,
    PHP_MINIT(ladybug),
    NULL,
    NULL,
    PHP_RSHUTDOWN(ladybug),
    PHP_MINFO(ladybug),
    PHP_LADYBUG_VERSION,
    PHP_MODULE_GLOBALS(ladybug),
    (void (*)(void *)) ladybug_globals_ctor,
    NULL,
    ZEND_MODULE_POST_ZEND_DEACTIVATE_N(ladybug),
    STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_LADYBUG
ZEND_GET_MODULE(ladybug)
#endif
