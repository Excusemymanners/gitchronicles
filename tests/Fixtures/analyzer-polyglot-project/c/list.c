#include "geo/point.h"
#include <stdio.h>

struct node {
    struct node *next;
    point_t value;
};

static int length(struct node *head) {
    return head == NULL ? 0 : 1 + length(head->next);
}
