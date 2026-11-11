Feature: Tag and untag subtrees with nested explicit tags, moves and workspaces

  As a user of the CR I want inherited subtree tags to stay correct when the same tag is set explicitly on
  nested nodes, when tagged subtrees are moved and when tags are changed in a workspace.

  These cases cover the projection updating the subtree tags of a whole subtree at once.

  Background:
    Given using no content dimensions
    And using the following node types:
    """yaml
    'Neos.ContentRepository.Testing:Document': {}
    """
    And using identifier "default", I define a content repository
    And I am in content repository "default"
    And I am user identified by "initiating-user-identifier"
    And the command CreateRootWorkspace is executed with payload:
      | Key                | Value           |
      | workspaceName      | "live"          |
      | newContentStreamId | "cs-identifier" |
    And I am in workspace "live" and dimension space point {}
    And the command CreateRootNodeAggregateWithNode is executed with payload:
      | Key             | Value                         |
      | nodeAggregateId | "root"                        |
      | nodeTypeName    | "Neos.ContentRepository:Root" |
    And the following CreateNodeAggregateWithNode commands are executed:
      | nodeAggregateId | nodeTypeName                            | parentNodeAggregateId |
      | a               | Neos.ContentRepository.Testing:Document | root                  |
      | a1              | Neos.ContentRepository.Testing:Document | a                     |
      | a1a             | Neos.ContentRepository.Testing:Document | a1                    |
      | a1a1            | Neos.ContentRepository.Testing:Document | a1a                   |
      | a1a1a           | Neos.ContentRepository.Testing:Document | a1a1                  |
      | a1b             | Neos.ContentRepository.Testing:Document | a1                    |
      | a2              | Neos.ContentRepository.Testing:Document | a                     |
      | b               | Neos.ContentRepository.Testing:Document | root                  |

  Scenario: Untagging a node whose descendant is explicitly tagged with the same tag
    When the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1"          |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1a1"        |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1a"         |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag2"        |
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1 (tag1*)
      a1a (tag2*,tag1)
       a1a1 (tag1*,tag2)
        a1a1a (tag1,tag2)
      a1b (tag1)
     a2
    """

    When the command UntagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1"          |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1
      a1a (tag2*)
       a1a1 (tag1*,tag2)
        a1a1a (tag1,tag2)
      a1b
     a2
    """

    When the command UntagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1a1"        |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1
      a1a (tag2*)
       a1a1 (tag2)
        a1a1a (tag2)
      a1b
     a2
    """

  Scenario: Untagging a node whose parent carries the same tag
    When the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a"           |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1"          |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command UntagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1"          |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a (tag1*)
     a1 (tag1)
      a1a (tag1)
       a1a1 (tag1)
        a1a1a (tag1)
      a1b (tag1)
     a2 (tag1)
    """

    When the command UntagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a"           |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1
      a1a
       a1a1
        a1a1a
      a1b
     a2
    """

  Scenario: Moving a subtree out of and back into a tagged node keeps nested explicit tags inherited below them
    When the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1"          |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1a1"        |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a1a"         |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag2"        |

    When the command MoveNodeAggregate is executed with payload:
      | Key                      | Value |
      | nodeAggregateId          | "a1a" |
      | newParentNodeAggregateId | "b"   |
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1 (tag1*)
      a1b (tag1)
     a2
    """
    And I expect node aggregate identifier "b" to lead to node cs-identifier;b;{}
    And I expect this node to have the following subtree with tags:
    """
    b
     a1a (tag2*)
      a1a1 (tag1*,tag2)
       a1a1a (tag1,tag2)
    """

    When the command MoveNodeAggregate is executed with payload:
      | Key                      | Value |
      | nodeAggregateId          | "a1a" |
      | newParentNodeAggregateId | "a1"  |
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1 (tag1*)
      a1b (tag1)
      a1a (tag2*,tag1)
       a1a1 (tag1*,tag2)
        a1a1a (tag1,tag2)
     a2
    """
    And I expect node aggregate identifier "b" to lead to node cs-identifier;b;{}
    And I expect this node to have the following subtree with tags:
    """
    b
    """

  Scenario: Tagging and untagging in a workspace does not change live until published
    When the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | nodeAggregateId              | "a"           |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command CreateWorkspace is executed with payload:
      | Key                | Value                |
      | workspaceName      | "user-test"          |
      | baseWorkspaceName  | "live"               |
      | newContentStreamId | "user-cs-identifier" |

    When the command UntagSubtree is executed with payload:
      | Key                          | Value         |
      | workspaceName                | "user-test"   |
      | nodeAggregateId              | "a"           |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag1"        |
    And the command TagSubtree is executed with payload:
      | Key                          | Value         |
      | workspaceName                | "user-test"   |
      | nodeAggregateId              | "a1"          |
      | nodeVariantSelectionStrategy | "allVariants" |
      | tag                          | "tag2"        |

    When I am in workspace "live" and dimension space point {}
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a (tag1*)
     a1 (tag1)
      a1a (tag1)
       a1a1 (tag1)
        a1a1a (tag1)
      a1b (tag1)
     a2 (tag1)
    """

    When I am in workspace "user-test" and dimension space point {}
    Then I expect node aggregate identifier "a" to lead to node user-cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1 (tag2*)
      a1a (tag2)
       a1a1 (tag2)
        a1a1a (tag2)
      a1b (tag2)
     a2
    """

    When the command PublishWorkspace is executed with payload:
      | Key                | Value         |
      | workspaceName      | "user-test"   |
      | newContentStreamId | "user-cs-new" |
    And I am in workspace "live" and dimension space point {}
    Then I expect node aggregate identifier "a" to lead to node cs-identifier;a;{}
    And I expect this node to have the following subtree with tags:
    """
    a
     a1 (tag2*)
      a1a (tag2)
       a1a1 (tag2)
        a1a1a (tag2)
      a1b (tag2)
     a2
    """
