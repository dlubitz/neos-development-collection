Feature: Create node aggregate with a succeeding sibling that has been scattered to another parent in a specialization

  As a user of the CR, when I create a node with a succeeding sibling,
  where that sibling has been moved to the new parent only in the generalization (relationDistributionStrategy "scatter"),
  I expect the node to be created in all covered dimension space points
  and the succeeding sibling to be ignored where it is not a child of the new parent.

  Background of this case: CreateNodeAggregateWithNode resolves the succeeding sibling per covered dimension space point
  only by its existence in that dimension space point (NodeCreationInternals::resolveInterdimensionalSiblingsForCreation()),
  not by its parent. So the published NodeAggregateWithNodeWasCreated event references the sibling for "gsw" as well,
  although in "gsw" it is still a child of the old parent. The projection has to cope with that.
  This sequence was observed in a production event stream (Neos 9.2, dimensions de / de_b with de_b->de).

  Background:
    Given using the following content dimensions:
      | Identifier | Values  | Generalizations |
      | language   | de, gsw | gsw->de         |
    And using the following node types:
    """yaml
    'Neos.ContentRepository.Testing:Document': []
    """
    And using identifier "default", I define a content repository
    And I am in content repository "default"
    And the command CreateRootWorkspace is executed with payload:
      | Key                | Value           |
      | workspaceName      | "live"          |
      | newContentStreamId | "cs-identifier" |
    And I am in workspace "live" and dimension space point {"language": "de"}
    And the command CreateRootNodeAggregateWithNode is executed with payload:
      | Key             | Value                         |
      | nodeAggregateId | "lady-eleonode-rootford"      |
      | nodeTypeName    | "Neos.ContentRepository:Root" |
    And the following CreateNodeAggregateWithNode commands are executed:
      | nodeAggregateId            | nodeTypeName                            | parentNodeAggregateId      | nodeName        |
      | sir-david-nodenborough     | Neos.ContentRepository.Testing:Document | lady-eleonode-rootford     | parent-document |
      | sir-nodeward-nodington-iii | Neos.ContentRepository.Testing:Document | lady-eleonode-rootford     | esquire         |
      | elder-destinode            | Neos.ContentRepository.Testing:Document | sir-nodeward-nodington-iii | elder-target    |
      | nody-mc-nodeface           | Neos.ContentRepository.Testing:Document | sir-david-nodenborough     | document        |

  Scenario: Move a node to a new parent in the generalization only, then create a node before it below the new parent
    # in "de" nody-mc-nodeface now is a child of sir-nodeward-nodington-iii, in "gsw" it stays a child of sir-david-nodenborough
    Given the command MoveNodeAggregate is executed with payload:
      | Key                          | Value                        |
      | nodeAggregateId              | "nody-mc-nodeface"           |
      | dimensionSpacePoint          | {"language": "de"}           |
      | newParentNodeAggregateId     | "sir-nodeward-nodington-iii" |
      | relationDistributionStrategy | "scatter"                    |

    When the command CreateNodeAggregateWithNode is executed with payload:
      | Key                              | Value                                     |
      | nodeAggregateId                  | "younger-mc-nodeface"                     |
      | nodeTypeName                     | "Neos.ContentRepository.Testing:Document" |
      | originDimensionSpacePoint        | {"language": "de"}                        |
      | parentNodeAggregateId            | "sir-nodeward-nodington-iii"              |
      | succeedingSiblingNodeAggregateId | "nody-mc-nodeface"                        |
      | nodeName                         | "younger-document"                        |

    Then I expect exactly 8 events to be published on stream "ContentStream:cs-identifier"
    And event at index 6 is of type "NodeAggregateWasMoved" with payload:
      | Key                           | Expected                                                          |
      | contentStreamId               | "cs-identifier"                                                   |
      | nodeAggregateId               | "nody-mc-nodeface"                                                |
      | newParentNodeAggregateId      | "sir-nodeward-nodington-iii"                                      |
      | succeedingSiblingsForCoverage | [{"dimensionSpacePoint":{"language":"de"},"nodeAggregateId":null}] |
    # the sibling is referenced for "gsw" as well, although it is not a child of the parent there
    And event at index 7 is of type "NodeAggregateWithNodeWasCreated" with payload:
      | Key                           | Expected                                                                                                                                         |
      | contentStreamId               | "cs-identifier"                                                                                                                                  |
      | nodeAggregateId               | "younger-mc-nodeface"                                                                                                                            |
      | parentNodeAggregateId         | "sir-nodeward-nodington-iii"                                                                                                                     |
      | succeedingSiblingsForCoverage | [{"dimensionSpacePoint":{"language":"de"},"nodeAggregateId":"nody-mc-nodeface"},{"dimensionSpacePoint":{"language":"gsw"},"nodeAggregateId":"nody-mc-nodeface"}] |

    When I am in workspace "live" and dimension space point {"language": "de"}
    Then I expect node aggregate identifier "younger-mc-nodeface" and node path "esquire/younger-document" to lead to node cs-identifier;younger-mc-nodeface;{"language": "de"}
    And I expect this node to be a child of node cs-identifier;sir-nodeward-nodington-iii;{"language": "de"}
    And I expect this node to have the following preceding siblings:
      | NodeDiscriminator                                   |
      | cs-identifier;elder-destinode;{"language": "de"}    |
    And I expect this node to have the following succeeding siblings:
      | NodeDiscriminator                                   |
      | cs-identifier;nody-mc-nodeface;{"language": "de"}   |

    When I am in workspace "live" and dimension space point {"language": "gsw"}
    # The requested sibling is not a child of the new parent in "gsw".
    # The sort order among the new parent's children is intentionally not asserted here:
    # 9.3 (position based) sorts the new node *before* elder-destinode, as it takes over the position of the
    # sibling below its other parent; appending it (after elder-destinode) would arguably be the expected behaviour.
    Then I expect node aggregate identifier "younger-mc-nodeface" and node path "esquire/younger-document" to lead to node cs-identifier;younger-mc-nodeface;{"language": "de"}
    And I expect this node to be a child of node cs-identifier;sir-nodeward-nodington-iii;{"language": "de"}
    And I expect this node to have no succeeding siblings
    And I expect node aggregate identifier "nody-mc-nodeface" and node path "parent-document/document" to lead to node cs-identifier;nody-mc-nodeface;{"language": "de"}
    And I expect this node to be a child of node cs-identifier;sir-david-nodenborough;{"language": "de"}