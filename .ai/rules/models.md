---
paths:
  - 'app/Models/**'
---

# Models

## Use observer and scope classes instead of the boot method
Put model event logic in a dedicated observer class (app/Observers, registered with the #[ObservedBy] attribute) and global scopes in dedicated scope classes (app/Models/Scopes, registered with the #[ScopedBy] attribute). Do not register event listeners or global scopes in the model's boot() or booted() method. Local scopes may stay on the model.
