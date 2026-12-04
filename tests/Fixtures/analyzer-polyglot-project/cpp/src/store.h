#include "item.h"

class Store : public Base {
public:
    Item load(int id);
private:
    void forget();
};
